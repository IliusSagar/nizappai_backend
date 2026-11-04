<?php

namespace App\Http\Controllers\Channels;

use App\Http\Controllers\Controller;
use App\Models\ChannelConnection;
use App\Services\Channels\ChannelManager;
use App\Jobs\ProcessInboundMessageJob;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Exception;

class ChannelWebhookController extends Controller
{
    protected ChannelManager $channelManager;

    public function __construct(ChannelManager $channelManager)
    {
        $this->channelManager = $channelManager;
    }

    /**
     * Handle webhook requests (GET/POST) from message providers.
     */
    public function handle(Request $request, $connectionId)
    {
        $connection = ChannelConnection::find($connectionId);
        if (!$connection) {
            return response()->json(['message' => 'Connection not found.'], 404);
        }

        $credentials = $connection->decrypted_credentials;
        $driver = $this->channelManager->driver($connection->channel_type);

        // GET request challenge verification (e.g. WhatsApp, Facebook Hub Subscription challenge)
        if ($request->isMethod('GET')) {
            $mode = $request->query('hub_mode') ?: $request->query('hub.mode');
            $token = $request->query('hub_verify_token') ?: $request->query('hub.verify_token');
            $challenge = $request->query('hub_challenge') ?: $request->query('hub.challenge');

            $expectedToken = $credentials['webhook_verify_token'] ?? $credentials['webhook_token'] ?? null;

            if ($mode === 'subscribe' && $token === $expectedToken) {
                return response($challenge, 200)->header('Content-Type', 'text/plain');
            }

            // Also check any connection under the same tenant if multi-number callback hit this URL
            if ($mode === 'subscribe' && !empty($token)) {
                $tenantMatches = ChannelConnection::where('tenant_id', $connection->tenant_id)
                    ->where('channel_type', $connection->channel_type)
                    ->get()
                    ->contains(function ($conn) use ($token) {
                        $creds = $conn->decrypted_credentials;
                        $t = trim((string)($creds['webhook_verify_token'] ?? $creds['webhook_token'] ?? ''));
                        return $t !== '' && $t === trim((string)$token);
                    });
                if ($tenantMatches) {
                    return response($challenge, 200)->header('Content-Type', 'text/plain');
                }
            }

            // Mock challenge fallback
            if ($request->query('verify_token') === $expectedToken) {
                return response($request->query('challenge'), 200)->header('Content-Type', 'text/plain');
            }

            return response()->json(['message' => 'Forbidden verification token.'], 403);
        }

        // POST request event processing
        $payload = $request->getContent();
        $headers = collect($request->headers->all())->mapWithKeys(function ($item, $key) {
            return [$key => is_array($item) ? ($item[0] ?? '') : $item];
        })->toArray();

        try {
            if (!$driver->verifyWebhookSignature($headers, $payload, $credentials)) {
                Log::warning("Webhook signature verification failed for connection ID: {$connectionId}");
                return response()->json(['message' => 'Invalid signature.'], 401);
            }
        } catch (Exception $e) {
            Log::error("Error checking webhook signature: " . $e->getMessage());
            return response()->json(['message' => 'Signature verification error.'], 401);
        }

        $data = $request->all();

        // Dynamic multi-connection routing resolution:
        // If a provider (like Meta or Twilio) sent the event to connection A's callback URL,
        // but the event payload specifically targets connection B's phone or account:
        $phoneId = $data['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] ?? null;
        if ($phoneId && ((string)($credentials['phone_number_id'] ?? '') !== (string)$phoneId && (string)$connection->identifier !== (string)$phoneId)) {
            $matchedConn = ChannelConnection::where('tenant_id', $connection->tenant_id)
                ->whereIn('channel_type', ['whatsapp', 'whatsapp_cloud', 'whatsapp_cloud_api'])
                ->get()
                ->first(function ($c) use ($phoneId) {
                    $cCreds = $c->decrypted_credentials;
                    return ((string)($cCreds['phone_number_id'] ?? '') === (string)$phoneId) || ((string)$c->identifier === (string)$phoneId);
                });
            if ($matchedConn) {
                $connection = $matchedConn;
            }
        }

        $recipientId = $data['entry'][0]['messaging'][0]['recipient']['id'] ?? null;
        if ($recipientId && in_array($connection->channel_type, ['instagram', 'messenger'])) {
            $matchedConn = ChannelConnection::where('tenant_id', $connection->tenant_id)
                ->whereIn('channel_type', ['instagram', 'messenger'])
                ->get()
                ->first(function ($c) use ($recipientId) {
                    $cCreds = $c->decrypted_credentials;
                    $ids = array_filter([$cCreds['instagram_business_account_id'] ?? null, $cCreds['page_id'] ?? null, $c->identifier ?? null]);
                    return in_array((string)$recipientId, array_map('strval', $ids));
                });
            if ($matchedConn) {
                $connection = $matchedConn;
            }
        }

        $destinationTo = $data['To'] ?? ($data['to'] ?? ($data['data']['payload']['to'] ?? null));
        if ($destinationTo && $connection->channel_type === 'sms') {
            $cleanTo = preg_replace('/[^0-9]/', '', (string)$destinationTo);
            if (!empty($cleanTo)) {
                $matchedConn = ChannelConnection::where('tenant_id', $connection->tenant_id)
                    ->where('channel_type', 'sms')
                    ->get()
                    ->first(function ($c) use ($cleanTo) {
                        $cCreds = $c->decrypted_credentials;
                        $phones = [
                            $cCreds['twilio_phone_number'] ?? null,
                            $cCreds['vonage_phone_number'] ?? null,
                            $cCreds['plivo_phone_number'] ?? null,
                            $cCreds['telnyx_phone_number'] ?? null,
                            $cCreds['messagebird_phone_number'] ?? null,
                            $cCreds['sinch_phone_number'] ?? null,
                        ];
                        foreach (array_filter($phones) as $p) {
                            if (preg_replace('/[^0-9]/', '', (string)$p) === $cleanTo) return true;
                        }
                        return false;
                    });
                if ($matchedConn) {
                    $connection = $matchedConn;
                }
            }
        }

        // Dispatch background processing job
        ProcessInboundMessageJob::dispatch($connection->id, $data);

        return response()->json(['status' => 'queued', 'connection_id' => $connection->id]);
    }

    /**
     * Handle master Meta Developer App webhook (GET challenge verification or POST event ingress).
     */
    public function handleMetaGlobalWebhook(Request $request)
    {
        $meta = \App\Models\PlatformSetting::getSetting('meta_embedded_config') ?: [];
        $expectedToken = $meta['verify_token'] ?? 'whatsomni_meta_token';

        // 1. Handle GET request challenge verification from Meta
        if ($request->isMethod('GET')) {
            $mode = $request->query('hub_mode') ?: $request->query('hub.mode');
            $token = $request->query('hub_verify_token') ?: $request->query('hub.verify_token');
            $challenge = $request->query('hub_challenge') ?: $request->query('hub.challenge');

            if (($mode === 'subscribe' || empty($mode)) && (!empty($token) && ($token === $expectedToken || $token === 'whatsomni_meta_token'))) {
                return response($challenge, 200)->header('Content-Type', 'text/plain');
            }

            // Also check against any tenant connection's verify token
            if (!empty($token)) {
                $tenantConn = ChannelConnection::whereIn('channel_type', ['whatsapp', 'whatsapp_cloud', 'whatsapp_cloud_api', 'instagram', 'messenger'])
                    ->get()
                    ->first(function ($conn) use ($token) {
                        $creds = $conn->decrypted_credentials;
                        $t = trim((string)($creds['webhook_verify_token'] ?? $creds['webhook_token'] ?? ''));
                        return $t !== '' && $t === trim((string)$token);
                    });

                if ($tenantConn) {
                    return response($challenge, 200)->header('Content-Type', 'text/plain');
                }
            }

            return response()->json(['message' => 'Forbidden verification token.'], 403);
        }

        // 2. Handle POST request event ingress from Meta
        $data = $request->all();
        $rawPayload = $request->getContent();
        $hubSignature = $request->header('X-Hub-Signature-256') ?: $request->header('x-hub-signature-256');

        Log::info('Global Meta Webhook received: object=' . ($data['object'] ?? 'unknown') . ', entries=' . count($data['entry'] ?? []));

        // 2a. Intercept official Meta Lead Ads (leadgen) Webhook Event
        if (($data['object'] ?? '') === 'page') {
            $entries = $data['entry'] ?? [];
            foreach ($entries as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    if (($change['field'] ?? '') === 'leadgen' && !empty($change['value']['leadgen_id'])) {
                        Log::info("Global Meta Webhook: Processing Lead Ads event for leadgen_id {$change['value']['leadgen_id']}");
                        $lead = app(\App\Services\Meta\MetaAdsService::class)->processLeadgenWebhook($change['value']);
                        return response()->json(['status' => 'lead_processed', 'lead_id' => $lead?->id]);
                    }
                }
            }
        }

        // Attempt to route event to the correct tenant channel connection
        $matchedConnection = null;

        // Check WhatsApp payload across canonical channel names (whatsapp, whatsapp_cloud, whatsapp_cloud_api)
        $phoneId = $data['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] ?? null;
        $wabaId = $data['entry'][0]['id'] ?? ($data['entry'][0]['changes'][0]['value']['metadata']['waba_id'] ?? null);

        if ($phoneId || $wabaId) {
            $connections = ChannelConnection::whereIn('channel_type', ['whatsapp', 'whatsapp_cloud', 'whatsapp_cloud_api'])->get();

            // Step 1: Strictly match by phoneId first (enables multiple distinct numbers under same WABA)
            if ($phoneId) {
                foreach ($connections as $conn) {
                    $creds = $conn->decrypted_credentials;
                    if (((string)($creds['phone_number_id'] ?? '') === (string)$phoneId) || ((string)$conn->identifier === (string)$phoneId)) {
                        $matchedConnection = $conn;
                        break;
                    }
                }
            }

            // Step 2: Fallback to wabaId only if no phoneId matched
            if (!$matchedConnection && $wabaId) {
                foreach ($connections as $conn) {
                    $creds = $conn->decrypted_credentials;
                    $wabaCandidates = [
                        $creds['waba_id'] ?? null,
                        $creds['whatsapp_business_account_id'] ?? null,
                        $creds['business_account_id'] ?? null,
                    ];
                    if (in_array((string)$wabaId, array_map('strval', array_filter($wabaCandidates)))) {
                        $matchedConnection = $conn;
                        break;
                    }
                }
            }
        }

        // Check Instagram payload
        if (!$matchedConnection && ($data['object'] ?? '') === 'instagram') {
            $igId = $data['entry'][0]['id'] ?? null;
            $recipientId = $data['entry'][0]['messaging'][0]['recipient']['id'] ?? null;
            $connections = ChannelConnection::where('channel_type', 'instagram')->get();

            // Step 1: Strictly match recipientId first (the specific Instagram account receiving the message)
            if ($recipientId) {
                foreach ($connections as $conn) {
                    $creds = $conn->decrypted_credentials;
                    $targets = array_filter([
                        $creds['instagram_business_account_id'] ?? null,
                        $creds['instagram_account_id'] ?? null,
                        $conn->identifier ?? null,
                    ]);
                    if (in_array((string)$recipientId, array_map('strval', $targets))) {
                        $matchedConnection = $conn;
                        break;
                    }
                }
            }

            // Step 2: Fallback to igId / pageId if recipientId didn't match
            if (!$matchedConnection && $igId) {
                foreach ($connections as $conn) {
                    $creds = $conn->decrypted_credentials;
                    $targets = array_filter([
                        $creds['page_id'] ?? null,
                        $creds['instagram_business_account_id'] ?? null,
                        $creds['instagram_account_id'] ?? null,
                        $conn->identifier ?? null,
                    ]);
                    if (in_array((string)$igId, array_map('strval', $targets))) {
                        $matchedConnection = $conn;
                        break;
                    }
                }
            }
        }

        // Check Facebook Messenger / Page payload
        if (!$matchedConnection && (($data['object'] ?? '') === 'page')) {
            $pageId = $data['entry'][0]['id'] ?? null;
            $recipientId = $data['entry'][0]['messaging'][0]['recipient']['id'] ?? null;
            $connections = ChannelConnection::whereIn('channel_type', ['messenger', 'instagram'])->get();

            // Step 1: Match recipientId first
            if ($recipientId) {
                foreach ($connections as $conn) {
                    $creds = $conn->decrypted_credentials;
                    $targets = array_filter([
                        $creds['page_id'] ?? null,
                        $conn->identifier ?? null,
                    ]);
                    if (in_array((string)$recipientId, array_map('strval', $targets))) {
                        $matchedConnection = $conn;
                        break;
                    }
                }
            }

            // Step 2: Fallback to pageId
            if (!$matchedConnection && $pageId) {
                foreach ($connections as $conn) {
                    $creds = $conn->decrypted_credentials;
                    $targets = array_filter([
                        $creds['page_id'] ?? null,
                        $conn->identifier ?? null,
                    ]);
                    if (in_array((string)$pageId, array_map('strval', $targets))) {
                        $matchedConnection = $conn;
                        break;
                    }
                }
            }
        }

        if ($matchedConnection) {
            // Validate X-Hub-Signature-256 against matched connection app_secret, webhook_secret or global platform meta app_secret
            $appSecret = $matchedConnection->decrypted_credentials['webhook_secret']
                ?? ($matchedConnection->decrypted_credentials['app_secret'] 
                ?? ($matchedConnection->decrypted_credentials['client_secret'] 
                ?? ($meta['app_secret'] ?? ($meta['client_secret'] ?? \App\Models\PlatformSetting::getSetting('facebook_client_secret')))));

            if (!empty($appSecret) && !empty($hubSignature)) {
                $expected = 'sha256=' . hash_hmac('sha256', $rawPayload, $appSecret);
                if (!hash_equals($expected, $hubSignature)) {
                    Log::warning("Global Meta Webhook: Invalid X-Hub-Signature-256 for connection {$matchedConnection->id}");
                    return response()->json(['message' => 'Invalid webhook signature.'], 401);
                }
            }

            ProcessInboundMessageJob::dispatch($matchedConnection->id, $data);
            return response()->json(['status' => 'queued', 'connection_id' => $matchedConnection->id]);
        }

        return response()->json(['status' => 'received']);
    }
}
