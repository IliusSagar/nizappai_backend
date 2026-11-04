<?php

namespace App\Services\Meta;

use App\Models\ChannelConnection;
use App\Models\MetaAdAccount;
use App\Models\MetaCampaign;
use App\Models\MetaAdSet;
use App\Models\MetaAd;
use App\Models\MetaAdInsight;
use App\Models\MetaAdLead;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\FlowExecution;
use App\Models\PlatformSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class MetaAdsService
{
    protected string $apiVersion = 'v21.0';
    protected string $baseUrl = 'https://graph.facebook.com';

    /**
     * Map Meta numeric account status code to readable uppercase string.
     * Official Meta Marketing API Ad Account Status Codes:
     * 1 = ACTIVE
     * 2 = DISABLED
     * 3 = UNSETTLED
     * 7 = PENDING_RISK_REVIEW
     * 8 = PENDING_SETTLEMENT
     * 9 = IN_GRACE_PERIOD
     * 100 = PENDING_CLOSURE
     * 101 = CLOSED
     * 201 = ANY_ACTIVE
     * 202 = ANY_CLOSED
     */
    public static function mapAccountStatus(mixed $status): string
    {
        if (is_numeric($status)) {
            return match ((int) $status) {
                1 => 'ACTIVE',
                2 => 'DISABLED',
                3 => 'UNSETTLED',
                7 => 'PENDING_REVIEW',
                8 => 'PENDING_SETTLEMENT',
                9 => 'IN_GRACE_PERIOD',
                100 => 'PENDING_CLOSURE',
                101 => 'CLOSED',
                default => 'UNKNOWN',
            };
        }

        if (is_string($status) && !empty($status)) {
            return strtoupper($status);
        }

        return 'ACTIVE';
    }

    /**
     * Convert Meta smallest currency units (cents / offset 100) to standard decimal currency.
     */
    public static function formatMetaAmount(mixed $amountInCents): float
    {
        if ($amountInCents === null || $amountInCents === '') {
            return 0.00;
        }

        return round(((float) $amountInCents) / 100, 2);
    }

    /**
     * Normalize raw Meta Ad Account data into platform standard format.
     */
    public static function normalizeAdAccountData(array $raw): array
    {
        $id = $raw['id'] ?? '';
        $accountId = $raw['account_id'] ?? (str_starts_with($id, 'act_') ? substr($id, 4) : $id);
        $cleanId = str_starts_with($id, 'act_') ? $id : "act_{$accountId}";

        $rawSpendCap = $raw['spend_cap'] ?? null;
        $spendCapFormatted = ($rawSpendCap !== null && $rawSpendCap !== '' && (float) $rawSpendCap > 0)
            ? self::formatMetaAmount($rawSpendCap)
            : null;

        $amountSpentFormatted = self::formatMetaAmount($raw['amount_spent'] ?? 0);
        $balanceFormatted = self::formatMetaAmount($raw['balance'] ?? 0);
        $status = self::mapAccountStatus($raw['account_status'] ?? 1);

        $businessName = $raw['business']['name'] ?? null;
        $businessId = $raw['business']['id'] ?? null;

        return [
            'id' => $cleanId,
            'meta_ad_account_id' => $cleanId,
            'account_id' => (string) $accountId,
            'name' => $raw['name'] ?? "Ad Account {$accountId}",
            'account_name' => $raw['name'] ?? "Ad Account {$accountId}",
            'account_status' => $status,
            'raw_account_status' => $raw['account_status'] ?? null,
            'currency' => strtoupper($raw['currency'] ?? 'USD'),
            'timezone_name' => $raw['timezone_name'] ?? 'UTC',
            'spend_cap' => $spendCapFormatted,
            'amount_spent' => $amountSpentFormatted,
            'balance' => $balanceFormatted,
            'business' => $raw['business'] ?? null,
            'business_name' => $businessName,
            'business_id' => $businessId,
            'disable_reason' => $raw['disable_reason'] ?? null,
            'owner' => $raw['owner'] ?? null,
            'raw_data' => $raw,
        ];
    }

    /**
     * Resolve the active access token for the given Ad Account or platform fallback.
     */
    public function resolveAccessToken(?MetaAdAccount $adAccount = null, ?int $tenantId = null): ?string
    {
        if ($adAccount && !empty($adAccount->access_token)) {
            return $adAccount->access_token;
        }

        $effectiveTenantId = $tenantId ?? ($adAccount ? $adAccount->tenant_id : null);

        if ($effectiveTenantId) {
            // Check connected WhatsApp channel credentials for Meta access token
            $channel = ChannelConnection::where('tenant_id', $effectiveTenantId)
                ->where('channel_type', 'whatsapp')
                ->where('status', 'active')
                ->first();

            if ($channel) {
                $creds = $channel->decrypted_credentials;
                if (!empty($creds['meta_access_token'])) {
                    return $creds['meta_access_token'];
                }
                if (!empty($creds['system_user_token'])) {
                    return $creds['system_user_token'];
                }
                if (!empty($creds['access_token'])) {
                    return $creds['access_token'];
                }
                if (!empty($creds['token'])) {
                    return $creds['token'];
                }
            }
        }

        $val = PlatformSetting::getSetting('meta_embedded_config');
        if (is_array($val)) {
            if (!empty($val['system_user_token'])) {
                return $val['system_user_token'];
            }
            if (!empty($val['access_token'])) {
                return $val['access_token'];
            }
        }

        return null;
    }

    /**
     * Test connection to a Meta Ad Account and fetch real-time genuine data.
     */
    public function verifyAdAccount(string $adAccountId, string $accessToken): array
    {
        $cleanId = str_starts_with($adAccountId, 'act_') ? $adAccountId : "act_{$adAccountId}";

        try {
            $response = Http::timeout(15)->get("{$this->baseUrl}/{$this->apiVersion}/{$cleanId}", [
                'access_token' => $accessToken,
                'fields' => 'id,account_id,name,account_status,currency,timezone_name,spend_cap,amount_spent,balance,business,owner,disable_reason',
            ]);

            if ($response->successful()) {
                $raw = $response->json();
                $normalized = self::normalizeAdAccountData($raw);

                return [
                    'success' => true,
                    'data' => $normalized,
                    'raw' => $raw,
                ];
            }

            return [
                'success' => false,
                'error' => $response->json()['error']['message'] ?? 'Failed to verify Ad Account with Meta.',
            ];
        } catch (Exception $e) {
            Log::error("MetaAdsService verifyAdAccount error: {$e->getMessage()}");
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Auto-discover all Ad Accounts associated with the given Meta access token.
     * Queries official endpoint: GET /v21.0/me/adaccounts
     */
    public function discoverAdAccounts(string $accessToken): array
    {
        try {
            $response = Http::timeout(20)->get("{$this->baseUrl}/{$this->apiVersion}/me/adaccounts", [
                'access_token' => $accessToken,
                'fields' => 'id,account_id,name,account_status,currency,timezone_name,spend_cap,amount_spent,balance,business,owner,disable_reason',
                'limit' => 100,
            ]);

            if ($response->successful()) {
                $items = $response->json()['data'] ?? [];
                $accounts = [];
                foreach ($items as $item) {
                    $accounts[] = self::normalizeAdAccountData($item);
                }

                return [
                    'success' => true,
                    'data' => $accounts,
                ];
            }

            return [
                'success' => false,
                'error' => $response->json()['error']['message'] ?? 'Failed to discover Ad Accounts from Meta.',
                'data' => [],
            ];
        } catch (Exception $e) {
            Log::error("MetaAdsService discoverAdAccounts error: {$e->getMessage()}");
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'data' => [],
            ];
        }
    }

    /**
     * Search targeting interests and behaviors via Meta Graph API.
     */
    public function searchTargeting(string $query, string $type = 'adinterest', ?string $accessToken = null, ?int $tenantId = null): array
    {
        $token = $accessToken ?? $this->resolveAccessToken(null, $tenantId);

        if (empty($token) || empty($query)) {
            return [];
        }

        try {
            $response = Http::timeout(10)->get("{$this->baseUrl}/{$this->apiVersion}/search", [
                'type' => $type,
                'q' => $query,
                'access_token' => $token,
                'limit' => 25,
            ]);

            if ($response->successful()) {
                return $response->json()['data'] ?? [];
            }

            return [];
        } catch (Exception $e) {
            Log::warning("MetaAdsService searchTargeting error: {$e->getMessage()}");
            return [];
        }
    }

    /**
     * Create Campaign on Meta Graph API.
     */
    public function createCampaignOnMeta(MetaCampaign $campaign): array
    {
        $adAccount = $campaign->adAccount;
        $token = $this->resolveAccessToken($adAccount);
        $cleanAccountId = str_starts_with($adAccount->meta_ad_account_id, 'act_') ? $adAccount->meta_ad_account_id : "act_{$adAccount->meta_ad_account_id}";

        if (empty($token)) {
            $err = 'No active Meta access token found. Please connect your Meta Ad Account with a valid token to publish.';
            $campaign->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        }

        try {
            $payload = [
                'name' => $campaign->name,
                'objective' => $campaign->objective,
                'status' => $campaign->status === 'ACTIVE' ? 'ACTIVE' : 'PAUSED',
                'buying_type' => $campaign->buying_type ?? 'AUCTION',
                'special_ad_categories' => empty($campaign->special_ad_categories) ? ['NONE'] : $campaign->special_ad_categories,
                'access_token' => $token,
            ];

            if ($campaign->budget_mode === 'CBO' && $campaign->daily_budget > 0) {
                $payload['daily_budget'] = (int) ($campaign->daily_budget * 100); // Meta uses cents
            }

            $response = Http::timeout(20)->post("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/campaigns", $payload);

            if ($response->successful()) {
                $metaId = $response->json()['id'] ?? null;
                $campaign->update(['meta_campaign_id' => $metaId, 'error_message' => null]);
                return ['success' => true, 'meta_campaign_id' => $metaId];
            }

            $err = $response->json()['error']['message'] ?? 'Meta API campaign creation error';
            $campaign->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        } catch (Exception $e) {
            Log::error("MetaAdsService createCampaignOnMeta error: {$e->getMessage()}");
            $campaign->update(['error_message' => $e->getMessage()]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Create Ad Set on Meta Graph API.
     */
    public function createAdSetOnMeta(MetaAdSet $adSet): array
    {
        $campaign = $adSet->campaign;
        $adAccount = $campaign->adAccount;
        $token = $this->resolveAccessToken($adAccount);
        $cleanAccountId = str_starts_with($adAccount->meta_ad_account_id, 'act_') ? $adAccount->meta_ad_account_id : "act_{$adAccount->meta_ad_account_id}";

        if (empty($token) || empty($campaign->meta_campaign_id)) {
            $err = 'A valid Meta access token and active Meta campaign are required to publish an Ad Set.';
            $adSet->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        }

        try {
            $payload = [
                'name' => $adSet->name,
                'campaign_id' => $campaign->meta_campaign_id,
                'status' => $adSet->status === 'ACTIVE' ? 'ACTIVE' : 'PAUSED',
                'optimization_goal' => $adSet->optimization_goal ?? 'CONVERSATIONS',
                'billing_event' => $adSet->billing_event ?? 'IMPRESSIONS',
                'access_token' => $token,
            ];

            if ($adSet->daily_budget > 0) {
                $payload['daily_budget'] = (int) ($adSet->daily_budget * 100);
            }

            if ($adSet->bid_amount > 0) {
                $payload['bid_amount'] = (int) ($adSet->bid_amount * 100);
            }

            if ($adSet->start_time) {
                $payload['start_time'] = $adSet->start_time->toIso8601String();
            }

            // Build dynamic targeting
            $targeting = $adSet->targeting_spec ?? [];
            if (!empty($targeting)) {
                $payload['targeting'] = json_encode($targeting);
            }

            // Click-to-WhatsApp destination parameters
            if ($adSet->destination_type === 'WHATSAPP') {
                $payload['destination_type'] = 'WHATSAPP';
                if (!empty($adSet->whatsapp_phone_number)) {
                    $payload['promoted_object'] = json_encode([
                        'whatsapp_phone_number' => $adSet->whatsapp_phone_number,
                    ]);
                }
            }

            $response = Http::timeout(20)->post("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/adsets", $payload);

            if ($response->successful()) {
                $metaId = $response->json()['id'] ?? null;
                $adSet->update(['meta_ad_set_id' => $metaId, 'error_message' => null]);
                return ['success' => true, 'meta_ad_set_id' => $metaId];
            }

            $err = $response->json()['error']['message'] ?? 'Meta API ad set creation error';
            $adSet->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        } catch (Exception $e) {
            Log::error("MetaAdsService createAdSetOnMeta error: {$e->getMessage()}");
            $adSet->update(['error_message' => $e->getMessage()]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Create Ad Creative & Ad on Meta Graph API.
     * Strictly complies with official Meta Marketing API specifications.
     */
    public function createAdOnMeta(MetaAd $ad): array
    {
        $adSet = $ad->adSet;
        $campaign = $adSet?->campaign;
        $adAccount = $campaign?->adAccount;
        $token = $this->resolveAccessToken($adAccount);
        $cleanAccountId = str_starts_with($adAccount->meta_ad_account_id, 'act_') ? $adAccount->meta_ad_account_id : "act_{$adAccount->meta_ad_account_id}";

        if (empty($token) || empty($adSet->meta_ad_set_id)) {
            $err = 'A valid Meta access token and published Meta Ad Set are required to publish an Ad Creative.';
            $ad->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        }

        try {
            // 1. Resolve destination link
            $waPhone = preg_replace('/\D/', '', $adSet->whatsapp_phone_number ?? '');
            $destinationLink = !empty($waPhone) ? "https://wa.me/{$waPhone}" : 'https://api.whatsapp.com/send';

            // 2. Build Creative Object Story Spec
            $mediaUrl = !empty($ad->media_urls[0]) ? $ad->media_urls[0] : null;

            if ($ad->creative_type === 'VIDEO') {
                $videoData = [
                    'message' => $ad->primary_text,
                    'title' => $ad->headline,
                    'call_to_action' => [
                        'type' => $ad->cta_type ?? 'SEND_WHATSAPP_MESSAGE',
                        'value' => [
                            'app_destination' => 'WHATSAPP',
                            'link' => $destinationLink,
                        ],
                    ],
                ];
                if (!empty($mediaUrl)) {
                    if (str_starts_with($mediaUrl, 'http://') || str_starts_with($mediaUrl, 'https://')) {
                        $videoData['image_url'] = $mediaUrl;
                    } elseif (preg_match('/^[a-f0-9]{32}$/i', $mediaUrl)) {
                        $videoData['video_id'] = $mediaUrl;
                    }
                }
                $objectStorySpec = ['video_data' => $videoData];
            } else {
                $linkData = [
                    'message' => $ad->primary_text,
                    'name' => $ad->headline,
                    'description' => $ad->description,
                    'link' => $destinationLink,
                    'call_to_action' => [
                        'type' => $ad->cta_type ?? 'SEND_WHATSAPP_MESSAGE',
                        'value' => [
                            'app_destination' => 'WHATSAPP',
                        ],
                    ],
                ];

                if (!empty($mediaUrl)) {
                    if (str_starts_with($mediaUrl, 'http://') || str_starts_with($mediaUrl, 'https://')) {
                        $linkData['picture'] = $mediaUrl;
                    } elseif (preg_match('/^[a-f0-9]{32}$/i', $mediaUrl)) {
                        $linkData['image_hash'] = $mediaUrl;
                    }
                }

                $objectStorySpec = ['link_data' => $linkData];
            }

            if ($ad->page_id) {
                $objectStorySpec['page_id'] = $ad->page_id;
            }

            if ($ad->instagram_actor_id) {
                $objectStorySpec['instagram_actor_id'] = $ad->instagram_actor_id;
            }

            $creativePayload = [
                'name' => "Creative: {$ad->name}",
                'object_story_spec' => json_encode($objectStorySpec),
                'access_token' => $token,
            ];

            $creativeRes = Http::timeout(20)->post("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/adcreatives", $creativePayload);

            $creativeId = $creativeRes->successful() ? ($creativeRes->json()['id'] ?? null) : null;

            if (!$creativeId) {
                $err = $creativeRes->json()['error']['message'] ?? 'Failed to create Ad Creative on Meta';
                $ad->update(['error_message' => $err]);
                return ['success' => false, 'error' => $err];
            }

            // 3. Create Ad with Creative ID
            $adResponse = Http::timeout(20)->post("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/ads", [
                'name' => $ad->name,
                'adset_id' => $adSet->meta_ad_set_id,
                'creative' => json_encode(['creative_id' => $creativeId]),
                'status' => $ad->status === 'ACTIVE' ? 'ACTIVE' : 'PAUSED',
                'access_token' => $token,
            ]);

            if ($adResponse->successful()) {
                $adId = $adResponse->json()['id'] ?? null;
                $ad->update([
                    'meta_ad_id' => $adId,
                    'meta_creative_id' => $creativeId,
                    'error_message' => null,
                ]);
                return ['success' => true, 'meta_ad_id' => $adId];
            }

            $err = $adResponse->json()['error']['message'] ?? 'Failed to create Ad on Meta';
            $ad->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        } catch (Exception $e) {
            Log::error("MetaAdsService createAdOnMeta error: {$e->getMessage()}");
            $ad->update(['error_message' => $e->getMessage()]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Update Campaign on Meta Graph API.
     * Official Meta endpoint: POST /{meta_campaign_id}
     */
    public function updateCampaignOnMeta(MetaCampaign $campaign, array $fields = []): array
    {
        $adAccount = $campaign->adAccount;
        $token = $this->resolveAccessToken($adAccount);

        if (empty($token) || empty($campaign->meta_campaign_id) || str_starts_with($campaign->meta_campaign_id, 'draft_')) {
            return ['success' => false, 'error' => 'Valid Meta access token and active Meta Campaign ID are required.'];
        }

        try {
            $payload = [
                'access_token' => $token,
            ];

            if (isset($fields['name'])) {
                $payload['name'] = $fields['name'];
            }

            if (isset($fields['status']) && in_array($fields['status'], ['ACTIVE', 'PAUSED', 'ARCHIVED'])) {
                $payload['status'] = $fields['status'];
            }

            if (isset($fields['daily_budget']) && (float) $fields['daily_budget'] > 0) {
                $payload['daily_budget'] = (int) round(((float) $fields['daily_budget']) * 100);
            }

            if (isset($fields['special_ad_categories']) && is_array($fields['special_ad_categories'])) {
                $payload['special_ad_categories'] = empty($fields['special_ad_categories']) ? ['NONE'] : $fields['special_ad_categories'];
            }

            $response = Http::timeout(20)->post("{$this->baseUrl}/{$this->apiVersion}/{$campaign->meta_campaign_id}", $payload);

            if ($response->successful()) {
                $campaign->update(['error_message' => null]);
                return ['success' => true];
            }

            $err = $response->json()['error']['message'] ?? 'Failed to update Campaign on Meta';
            $campaign->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        } catch (Exception $e) {
            Log::error("MetaAdsService updateCampaignOnMeta error: {$e->getMessage()}");
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Update Ad Set on Meta Graph API.
     * Official Meta endpoint: POST /{meta_ad_set_id}
     */
    public function updateAdSetOnMeta(MetaAdSet $adSet, array $fields = []): array
    {
        $campaign = $adSet->campaign;
        $adAccount = $campaign?->adAccount;
        $token = $this->resolveAccessToken($adAccount);

        if (empty($token) || empty($adSet->meta_ad_set_id) || str_starts_with($adSet->meta_ad_set_id, 'draft_')) {
            return ['success' => false, 'error' => 'Valid Meta access token and active Meta Ad Set ID are required.'];
        }

        try {
            $payload = [
                'access_token' => $token,
            ];

            if (isset($fields['name'])) {
                $payload['name'] = $fields['name'];
            }

            if (isset($fields['status']) && in_array($fields['status'], ['ACTIVE', 'PAUSED', 'ARCHIVED'])) {
                $payload['status'] = $fields['status'];
            }

            if (isset($fields['daily_budget']) && (float) $fields['daily_budget'] > 0) {
                $payload['daily_budget'] = (int) round(((float) $fields['daily_budget']) * 100);
            }

            if (isset($fields['bid_amount']) && (float) $fields['bid_amount'] > 0) {
                $payload['bid_amount'] = (int) round(((float) $fields['bid_amount']) * 100);
            }

            if (isset($fields['start_time'])) {
                $payload['start_time'] = Carbon::parse($fields['start_time'])->toIso8601String();
            }

            if (isset($fields['end_time'])) {
                $payload['end_time'] = Carbon::parse($fields['end_time'])->toIso8601String();
            }

            if (isset($fields['targeting_spec']) && is_array($fields['targeting_spec'])) {
                $payload['targeting'] = json_encode($fields['targeting_spec']);
            }

            if (isset($fields['destination_type']) && $fields['destination_type'] === 'WHATSAPP') {
                $payload['destination_type'] = 'WHATSAPP';
                if (!empty($fields['whatsapp_phone_number'])) {
                    $payload['promoted_object'] = json_encode([
                        'whatsapp_phone_number' => $fields['whatsapp_phone_number'],
                    ]);
                }
            }

            $response = Http::timeout(20)->post("{$this->baseUrl}/{$this->apiVersion}/{$adSet->meta_ad_set_id}", $payload);

            if ($response->successful()) {
                $adSet->update(['error_message' => null]);
                return ['success' => true];
            }

            $err = $response->json()['error']['message'] ?? 'Failed to update Ad Set on Meta';
            $adSet->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        } catch (Exception $e) {
            Log::error("MetaAdsService updateAdSetOnMeta error: {$e->getMessage()}");
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Update Ad on Meta Graph API.
     * Official Meta endpoint: POST /{meta_ad_id}
     */
    public function updateAdOnMeta(MetaAd $ad, array $fields = []): array
    {
        $adSet = $ad->adSet;
        $campaign = $adSet?->campaign;
        $adAccount = $campaign?->adAccount;
        $token = $this->resolveAccessToken($adAccount);

        if (empty($token) || empty($ad->meta_ad_id) || str_starts_with($ad->meta_ad_id, 'draft_')) {
            return ['success' => false, 'error' => 'Valid Meta access token and active Meta Ad ID are required.'];
        }

        try {
            $payload = [
                'access_token' => $token,
            ];

            if (isset($fields['name'])) {
                $payload['name'] = $fields['name'];
            }

            if (isset($fields['status']) && in_array($fields['status'], ['ACTIVE', 'PAUSED', 'ARCHIVED'])) {
                $payload['status'] = $fields['status'];
            }

            // If creative parameters changed, create a new ad creative on Meta and link it to this ad
            $creativeChanged = isset($fields['primary_text']) || isset($fields['headline']) || isset($fields['description']) || isset($fields['media_urls']) || isset($fields['cta_type']);
            if ($creativeChanged) {
                $cleanAccountId = str_starts_with($adAccount->meta_ad_account_id, 'act_') ? $adAccount->meta_ad_account_id : "act_{$adAccount->meta_ad_account_id}";

                $primaryText = $fields['primary_text'] ?? $ad->primary_text;
                $headline = $fields['headline'] ?? $ad->headline;
                $description = $fields['description'] ?? $ad->description;
                $ctaType = $fields['cta_type'] ?? $ad->cta_type ?? 'SEND_WHATSAPP_MESSAGE';
                $mediaUrls = $fields['media_urls'] ?? $ad->media_urls ?? [];
                $mediaUrl = $mediaUrls[0] ?? null;

                $waPhone = preg_replace('/\D/', '', $adSet->whatsapp_phone_number ?? '');
                $destinationLink = !empty($waPhone) ? "https://wa.me/{$waPhone}" : 'https://api.whatsapp.com/send';

                $linkData = [
                    'message' => $primaryText,
                    'name' => $headline,
                    'description' => $description,
                    'link' => $destinationLink,
                    'call_to_action' => [
                        'type' => $ctaType,
                        'value' => [
                            'app_destination' => 'WHATSAPP',
                        ],
                    ],
                ];

                if (!empty($mediaUrl)) {
                    if (str_starts_with($mediaUrl, 'http://') || str_starts_with($mediaUrl, 'https://')) {
                        $linkData['picture'] = $mediaUrl;
                    } elseif (preg_match('/^[a-f0-9]{32}$/i', $mediaUrl)) {
                        $linkData['image_hash'] = $mediaUrl;
                    }
                }

                $objectStorySpec = ['link_data' => $linkData];
                if ($ad->page_id) {
                    $objectStorySpec['page_id'] = $ad->page_id;
                }
                if ($ad->instagram_actor_id) {
                    $objectStorySpec['instagram_actor_id'] = $ad->instagram_actor_id;
                }

                $creativeRes = Http::timeout(20)->post("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/adcreatives", [
                    'name' => "Creative: {$ad->name} (Updated)",
                    'object_story_spec' => json_encode($objectStorySpec),
                    'access_token' => $token,
                ]);

                if ($creativeRes->successful()) {
                    $newCreativeId = $creativeRes->json()['id'] ?? null;
                    if ($newCreativeId) {
                        $payload['creative'] = json_encode(['creative_id' => $newCreativeId]);
                        $ad->update(['meta_creative_id' => $newCreativeId]);
                    }
                }
            }

            $response = Http::timeout(20)->post("{$this->baseUrl}/{$this->apiVersion}/{$ad->meta_ad_id}", $payload);

            if ($response->successful()) {
                $ad->update(['error_message' => null]);
                return ['success' => true];
            }

            $err = $response->json()['error']['message'] ?? 'Failed to update Ad on Meta';
            $ad->update(['error_message' => $err]);
            return ['success' => false, 'error' => $err];
        } catch (Exception $e) {
            Log::error("MetaAdsService updateAdOnMeta error: {$e->getMessage()}");
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Import / Sync all Campaigns, Ad Sets, and Ads from Meta Marketing API.
     * Guarantees 100% genuine data fetched directly from Meta Graph API.
     */
    public function syncCampaignsFromMeta(MetaAdAccount $adAccount): array
    {
        $token = $this->resolveAccessToken($adAccount);
        $cleanAccountId = str_starts_with($adAccount->meta_ad_account_id, 'act_') ? $adAccount->meta_ad_account_id : "act_{$adAccount->meta_ad_account_id}";

        if (empty($token)) {
            return [
                'success' => false,
                'error' => 'No active Meta access token found for this Ad Account.',
            ];
        }

        try {
            $campaignsSynced = 0;
            $adSetsSynced = 0;
            $adsSynced = 0;

            // 1. Fetch Campaigns from Meta
            $campRes = Http::timeout(25)->get("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/campaigns", [
                'fields' => 'id,name,objective,status,buying_type,budget_mode,daily_budget,lifetime_budget,special_ad_categories,created_time,updated_time',
                'access_token' => $token,
                'limit' => 100,
            ]);

            if (!$campRes->successful()) {
                return [
                    'success' => false,
                    'error' => $campRes->json()['error']['message'] ?? 'Failed to fetch campaigns from Meta.',
                ];
            }

            $rawCampaigns = $campRes->json()['data'] ?? [];
            $campaignMap = [];

            foreach ($rawCampaigns as $rawCamp) {
                $metaCampId = (string) ($rawCamp['id'] ?? '');
                if (empty($metaCampId)) continue;

                $dailyBudget = isset($rawCamp['daily_budget']) ? self::formatMetaAmount($rawCamp['daily_budget']) : null;
                $lifetimeBudget = isset($rawCamp['lifetime_budget']) ? self::formatMetaAmount($rawCamp['lifetime_budget']) : null;
                $budgetMode = ($dailyBudget > 0 || $lifetimeBudget > 0) ? 'CBO' : 'ABO';

                $campaign = MetaCampaign::updateOrCreate(
                    [
                        'tenant_id' => $adAccount->tenant_id,
                        'meta_campaign_id' => $metaCampId,
                    ],
                    [
                        'meta_ad_account_id' => $adAccount->id,
                        'name' => $rawCamp['name'] ?? "Campaign {$metaCampId}",
                        'objective' => $rawCamp['objective'] ?? 'MESSAGES',
                        'buying_type' => $rawCamp['buying_type'] ?? 'AUCTION',
                        'status' => strtoupper($rawCamp['status'] ?? 'PAUSED'),
                        'budget_mode' => $budgetMode,
                        'daily_budget' => $dailyBudget,
                        'lifetime_budget' => $lifetimeBudget,
                        'special_ad_categories' => $rawCamp['special_ad_categories'] ?? [],
                        'error_message' => null,
                    ]
                );

                $campaignMap[$metaCampId] = $campaign->id;
                $campaignsSynced++;
            }

            // 2. Fetch Ad Sets from Meta
            $adSetRes = Http::timeout(25)->get("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/adsets", [
                'fields' => 'id,name,campaign_id,status,optimization_goal,billing_event,daily_budget,lifetime_budget,bid_amount,start_time,end_time,destination_type,promoted_object,targeting',
                'access_token' => $token,
                'limit' => 100,
            ]);

            $rawAdSets = $adSetRes->successful() ? ($adSetRes->json()['data'] ?? []) : [];
            $adSetMap = [];

            foreach ($rawAdSets as $rawAdSet) {
                $metaAdSetId = (string) ($rawAdSet['id'] ?? '');
                $parentMetaCampId = (string) ($rawAdSet['campaign_id'] ?? '');
                if (empty($metaAdSetId)) continue;

                $localCampId = $campaignMap[$parentMetaCampId] ?? null;
                if (!$localCampId) {
                    $foundCamp = MetaCampaign::where('tenant_id', $adAccount->tenant_id)
                        ->where('meta_campaign_id', $parentMetaCampId)
                        ->first();
                    $localCampId = $foundCamp?->id;
                }

                if (!$localCampId) continue;

                $adSetDailyBudget = isset($rawAdSet['daily_budget']) ? self::formatMetaAmount($rawAdSet['daily_budget']) : null;
                $adSetLifetimeBudget = isset($rawAdSet['lifetime_budget']) ? self::formatMetaAmount($rawAdSet['lifetime_budget']) : null;
                $bidAmount = isset($rawAdSet['bid_amount']) ? self::formatMetaAmount($rawAdSet['bid_amount']) : null;

                $destType = strtoupper($rawAdSet['destination_type'] ?? 'WHATSAPP');
                $promotedObj = $rawAdSet['promoted_object'] ?? [];
                $whatsappNumber = $promotedObj['whatsapp_phone_number'] ?? null;
                if ($whatsappNumber && empty($destType)) {
                    $destType = 'WHATSAPP';
                }

                $adSet = MetaAdSet::updateOrCreate(
                    [
                        'tenant_id' => $adAccount->tenant_id,
                        'meta_ad_set_id' => $metaAdSetId,
                    ],
                    [
                        'meta_campaign_id' => $localCampId,
                        'name' => $rawAdSet['name'] ?? "Ad Set {$metaAdSetId}",
                        'status' => strtoupper($rawAdSet['status'] ?? 'PAUSED'),
                        'optimization_goal' => $rawAdSet['optimization_goal'] ?? 'CONVERSATIONS',
                        'billing_event' => $rawAdSet['billing_event'] ?? 'IMPRESSIONS',
                        'bid_amount' => $bidAmount,
                        'daily_budget' => $adSetDailyBudget,
                        'lifetime_budget' => $adSetLifetimeBudget,
                        'start_time' => !empty($rawAdSet['start_time']) ? Carbon::parse($rawAdSet['start_time']) : null,
                        'end_time' => !empty($rawAdSet['end_time']) ? Carbon::parse($rawAdSet['end_time']) : null,
                        'destination_type' => $destType ?: 'WHATSAPP',
                        'whatsapp_phone_number' => $whatsappNumber,
                        'targeting_spec' => $rawAdSet['targeting'] ?? [],
                        'error_message' => null,
                    ]
                );

                $adSetMap[$metaAdSetId] = $adSet->id;
                $adSetsSynced++;
            }

            // 3. Fetch Ads from Meta
            $adRes = Http::timeout(25)->get("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/ads", [
                'fields' => 'id,name,adset_id,status,creative{id,name,title,body,object_story_spec,image_url,thumbnail_url},preview_shareable_link',
                'access_token' => $token,
                'limit' => 100,
            ]);

            $rawAds = $adRes->successful() ? ($adRes->json()['data'] ?? []) : [];

            foreach ($rawAds as $rawAd) {
                $metaAdId = (string) ($rawAd['id'] ?? '');
                $parentMetaAdSetId = (string) ($rawAd['adset_id'] ?? '');
                if (empty($metaAdId)) continue;

                $localAdSetId = $adSetMap[$parentMetaAdSetId] ?? null;
                if (!$localAdSetId) {
                    $foundAdSet = MetaAdSet::where('tenant_id', $adAccount->tenant_id)
                        ->where('meta_ad_set_id', $parentMetaAdSetId)
                        ->first();
                    $localAdSetId = $foundAdSet?->id;
                }

                if (!$localAdSetId) continue;

                $creative = $rawAd['creative'] ?? [];
                $metaCreativeId = $creative['id'] ?? null;
                $objectStorySpec = $creative['object_story_spec'] ?? [];
                $linkData = $objectStorySpec['link_data'] ?? [];
                $videoData = $objectStorySpec['video_data'] ?? [];

                $primaryText = $linkData['message'] ?? $videoData['message'] ?? $creative['body'] ?? '';
                $headline = $linkData['name'] ?? $videoData['title'] ?? $creative['title'] ?? '';
                $description = $linkData['description'] ?? null;
                $ctaType = $linkData['call_to_action']['type'] ?? $videoData['call_to_action']['type'] ?? 'SEND_WHATSAPP_MESSAGE';
                $pageId = $objectStorySpec['page_id'] ?? null;
                $instagramActorId = $objectStorySpec['instagram_actor_id'] ?? null;

                $mediaUrl = $linkData['picture'] ?? $linkData['image_url'] ?? $creative['image_url'] ?? $creative['thumbnail_url'] ?? null;
                $mediaUrls = $mediaUrl ? [$mediaUrl] : [];

                MetaAd::updateOrCreate(
                    [
                        'tenant_id' => $adAccount->tenant_id,
                        'meta_ad_id' => $metaAdId,
                    ],
                    [
                        'meta_ad_set_id' => $localAdSetId,
                        'meta_creative_id' => $metaCreativeId,
                        'name' => $rawAd['name'] ?? "Ad {$metaAdId}",
                        'status' => strtoupper($rawAd['status'] ?? 'PAUSED'),
                        'page_id' => $pageId,
                        'instagram_actor_id' => $instagramActorId,
                        'creative_type' => !empty($videoData) ? 'VIDEO' : 'IMAGE',
                        'primary_text' => $primaryText,
                        'headline' => $headline,
                        'description' => $description,
                        'cta_type' => $ctaType,
                        'media_urls' => $mediaUrls,
                        'meta_preview_url' => $rawAd['preview_shareable_link'] ?? null,
                        'error_message' => null,
                    ]
                );

                $adsSynced++;
            }

            // 4. Sync telemetry insights for account
            $insightsRes = $this->syncInsightsForAccount($adAccount, 'last_30d');

            return [
                'success' => true,
                'campaigns_synced' => $campaignsSynced,
                'ad_sets_synced' => $adSetsSynced,
                'ads_synced' => $adsSynced,
                'insights_synced' => $insightsRes['synced'] ?? 0,
            ];
        } catch (Exception $e) {
            Log::error("MetaAdsService syncCampaignsFromMeta error: {$e->getMessage()}");
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Update status (ACTIVE / PAUSED) on Meta Graph API.
     */
    public function updateEntityStatus(string $metaId, string $status, ?MetaAdAccount $adAccount = null, ?int $tenantId = null): bool
    {
        $token = $this->resolveAccessToken($adAccount, $tenantId);

        if (empty($token) || empty($metaId) || str_starts_with($metaId, 'draft_')) {
            return false;
        }

        try {
            $res = Http::timeout(15)->post("{$this->baseUrl}/{$this->apiVersion}/{$metaId}", [
                'status' => $status === 'ACTIVE' ? 'ACTIVE' : 'PAUSED',
                'access_token' => $token,
            ]);

            return $res->successful();
        } catch (Exception $e) {
            Log::warning("MetaAdsService updateEntityStatus error: {$e->getMessage()}");
            return false;
        }
    }

    /**
     * Sync daily insights telemetry from Meta.
     * Strictly complies with official Meta Marketing API (v21.0/v22.0).
     */
    public function syncInsightsForAccount(MetaAdAccount $adAccount, string $datePreset = 'last_30d'): array
    {
        $token = $this->resolveAccessToken($adAccount);
        $cleanAccountId = str_starts_with($adAccount->meta_ad_account_id, 'act_') ? $adAccount->meta_ad_account_id : "act_{$adAccount->meta_ad_account_id}";

        if (empty($token)) {
            return ['synced' => 0, 'error' => 'No active Meta access token found for this Ad Account.'];
        }

        try {
            $count = 0;
            $url = "{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/insights";
            $queryParams = [
                'date_preset' => $datePreset,
                'level' => 'ad',
                'time_increment' => '1',
                'fields' => 'ad_id,adset_id,campaign_id,date_start,impressions,reach,spend,clicks,ctr,cpc,cpm,actions,action_values,cost_per_action_type',
                'access_token' => $token,
                'limit' => 500,
            ];

            // Follow Meta Graph API pagination loop (up to 10 pages)
            $pages = 0;
            while ($url && $pages < 10) {
                $pages++;
                $response = Http::timeout(25)->get($url, $queryParams);
                if (!$response->successful()) {
                    if ($count > 0) break; // If first page succeeded and next failed, preserve synced count
                    return ['synced' => 0, 'error' => $response->json()['error']['message'] ?? 'API error'];
                }

                $json = $response->json();
                $items = $json['data'] ?? [];

                foreach ($items as $item) {
                    $metaAdId = $item['ad_id'] ?? null;
                    $date = $item['date_start'] ?? null;
                    if (!$date) continue;

                    $localAd = $metaAdId ? MetaAd::where('tenant_id', $adAccount->tenant_id)
                        ->where('meta_ad_id', $metaAdId)
                        ->first() : null;

                    $localCampId = null;
                    $localAdSetId = null;

                    if ($localAd) {
                        $localAdSetId = $localAd->meta_ad_set_id;
                        $localCampId = $localAd->adSet?->meta_campaign_id;
                    } else {
                        // Fallback resolution using meta_campaign_id and meta_ad_set_id returned by Meta
                        if (!empty($item['campaign_id'])) {
                            $camp = MetaCampaign::where('tenant_id', $adAccount->tenant_id)
                                ->where('meta_campaign_id', $item['campaign_id'])
                                ->first();
                            $localCampId = $camp?->id;
                        }
                        if (!empty($item['adset_id'])) {
                            $adSet = MetaAdSet::where('tenant_id', $adAccount->tenant_id)
                                ->where('meta_ad_set_id', $item['adset_id'])
                                ->first();
                            $localAdSetId = $adSet?->id;
                        }
                    }

                    $actions = $item['actions'] ?? [];
                    $convsStarted = 0;
                    $leadsCount = 0;
                    $purchasesCount = 0;

                    foreach ($actions as $act) {
                        $actionType = $act['action_type'] ?? '';
                        $val = (int) ($act['value'] ?? 0);
                        if (in_array($actionType, [
                            'onsite_conversion.messaging_conversation_started_7d',
                            'messaging_conversation_started',
                            'onsite_conversion.messaging_first_reply',
                            'onsite_conversion.messaging_user_initiated'
                        ])) {
                            $convsStarted += $val;
                        }
                        if (in_array($actionType, [
                            'lead',
                            'on_facebook_lead',
                            'leadgen_grouped',
                            'contact_lead'
                        ])) {
                            $leadsCount += $val;
                        }
                        if (in_array($actionType, ['purchase', 'omni_purchase'])) {
                            $purchasesCount += $val;
                        }
                    }

                    $spend = (float) ($item['spend'] ?? 0.00);

                    // Extract official Meta cost_per_action_type if available
                    $costPerConv = 0.00;
                    if (!empty($item['cost_per_action_type']) && is_array($item['cost_per_action_type'])) {
                        foreach ($item['cost_per_action_type'] as $cpa) {
                            if (in_array($cpa['action_type'] ?? '', [
                                'onsite_conversion.messaging_conversation_started_7d',
                                'messaging_conversation_started'
                            ])) {
                                $costPerConv = (float) ($cpa['value'] ?? 0.00);
                                break;
                            }
                        }
                    }
                    if ($costPerConv === 0.00 && $convsStarted > 0) {
                        $costPerConv = round($spend / $convsStarted, 4);
                    }

                    MetaAdInsight::updateOrCreate(
                        [
                            'tenant_id' => $adAccount->tenant_id,
                            'meta_ad_account_id' => $adAccount->id,
                            'meta_ad_id' => $localAd ? $localAd->id : null,
                            'meta_ad_set_id' => $localAdSetId,
                            'meta_campaign_id' => $localCampId,
                            'date' => $date,
                        ],
                        [
                            'impressions' => (int) ($item['impressions'] ?? 0),
                            'reach' => (int) ($item['reach'] ?? ($item['impressions'] ?? 0)),
                            'spend' => $spend,
                            'clicks' => (int) ($item['clicks'] ?? 0),
                            'ctr' => (float) ($item['ctr'] ?? 0.00),
                            'cpc' => (float) ($item['cpc'] ?? 0.00),
                            'cpm' => (float) ($item['cpm'] ?? 0.00),
                            'conversations_started' => $convsStarted,
                            'cost_per_conversation' => $costPerConv,
                            'leads_count' => $leadsCount,
                            'purchases_count' => $purchasesCount,
                            'raw_meta_data' => $item,
                        ]
                    );

                    $count++;
                }

                // Check for next pagination URL
                $next = $json['paging']['next'] ?? null;
                if ($next) {
                    $url = $next;
                    $queryParams = []; // Parameters already encoded in next URL
                } else {
                    break;
                }
            }

            // Sync official Meta publisher platform breakdown
            $this->fetchPublisherPlatformBreakdown($adAccount, $datePreset);

            return ['synced' => $count, 'status' => 'success'];
        } catch (Exception $e) {
            Log::error("MetaAdsService syncInsights error: {$e->getMessage()}");
            return ['synced' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * Fetch authentic Publisher Platform Breakdown directly from Meta Marketing API.
     * Endpoints: GET /{act_id}/insights?breakdowns=publisher_platform
     */
    public function fetchPublisherPlatformBreakdown(MetaAdAccount $adAccount, string $datePreset = 'last_30d'): array
    {
        $token = $this->resolveAccessToken($adAccount);
        $cleanAccountId = str_starts_with($adAccount->meta_ad_account_id, 'act_') ? $adAccount->meta_ad_account_id : "act_{$adAccount->meta_ad_account_id}";

        if (empty($token)) {
            return [];
        }

        try {
            $response = Http::timeout(25)->get("{$this->baseUrl}/{$this->apiVersion}/{$cleanAccountId}/insights", [
                'date_preset' => $datePreset,
                'breakdowns' => 'publisher_platform',
                'fields' => 'spend,impressions,reach,clicks,actions',
                'access_token' => $token,
                'limit' => 50,
            ]);

            if (!$response->successful()) {
                Log::warning("fetchPublisherPlatformBreakdown failed: " . $response->body());
                return [];
            }

            $rawItems = $response->json()['data'] ?? [];
            $totalSpend = 0.0;
            $breakdown = [];

            foreach ($rawItems as $item) {
                $spend = (float) ($item['spend'] ?? 0.0);
                $totalSpend += $spend;
                $convs = 0;
                foreach ($item['actions'] ?? [] as $act) {
                    if (in_array($act['action_type'] ?? '', [
                        'onsite_conversion.messaging_conversation_started_7d',
                        'messaging_conversation_started',
                        'onsite_conversion.messaging_first_reply'
                    ])) {
                        $convs += (int) ($act['value'] ?? 0);
                    }
                }

                $platformKey = strtolower($item['publisher_platform'] ?? 'unknown');
                $platformName = match ($platformKey) {
                    'instagram' => 'Instagram',
                    'facebook' => 'Facebook',
                    'messenger' => 'Messenger',
                    'audience_network' => 'Audience Network',
                    default => ucfirst($platformKey)
                };

                $breakdown[$platformKey] = [
                    'key' => $platformKey,
                    'name' => $platformName,
                    'spend' => $spend,
                    'conversations' => $convs,
                    'clicks' => (int) ($item['clicks'] ?? 0),
                    'impressions' => (int) ($item['impressions'] ?? 0),
                    'reach' => (int) ($item['reach'] ?? 0),
                ];
            }

            // Calculate exact percentage shares
            $result = [];
            foreach ($breakdown as $b) {
                $b['share'] = $totalSpend > 0 ? round(($b['spend'] / $totalSpend) * 100, 1) : 0.0;
                $result[] = $b;
            }

            // Persist platform breakdown into ad account metadata
            $metadata = $adAccount->metadata ?? [];
            $metadata['platform_breakdown'] = $result;
            $metadata['platform_breakdown_synced_at'] = now()->toIso8601String();
            $adAccount->update(['metadata' => $metadata]);

            return $result;
        } catch (Exception $e) {
            Log::error("fetchPublisherPlatformBreakdown error: {$e->getMessage()}");
            return [];
        }
    }

    /**
     * Fetch authentic lead details from Meta Graph API by leadgen_id.
     * GET /{leadgen_id}?fields=id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,is_organic,platform,field_data
     */
    public function fetchLeadDetails(string $leadgenId, ?MetaAdAccount $adAccount = null, ?int $tenantId = null): ?array
    {
        $token = $this->resolveAccessToken($adAccount, $tenantId);
        if (empty($token)) {
            Log::warning("fetchLeadDetails: No Meta access token resolved for leadgen_id {$leadgenId}");
            return null;
        }

        try {
            $response = Http::timeout(20)->get("{$this->baseUrl}/{$this->apiVersion}/{$leadgenId}", [
                'fields' => 'id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,is_organic,platform,field_data',
                'access_token' => $token,
            ]);

            if (!$response->successful()) {
                Log::error("fetchLeadDetails failed for {$leadgenId}: " . $response->body());
                return null;
            }

            return $response->json();
        } catch (Exception $e) {
            Log::error("fetchLeadDetails exception: {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Process official incoming Meta Leadgen Webhook change event.
     * Creates or updates Contact in CRM and records MetaAdLead.
     */
    public function processLeadgenWebhook(array $changeValue, ?int $tenantId = null): ?MetaAdLead
    {
        try {
            $leadgenId = (string) ($changeValue['leadgen_id'] ?? '');
            $adId = (string) ($changeValue['ad_id'] ?? '');
            $formId = (string) ($changeValue['form_id'] ?? '');
            $pageId = (string) ($changeValue['page_id'] ?? '');

            if (empty($leadgenId)) return null;

            // Resolve tenant if not provided
            if (!$tenantId) {
                if ($adId) {
                    $metaAd = MetaAd::where('meta_ad_id', $adId)->first();
                    $tenantId = $metaAd?->tenant_id;
                }
                if (!$tenantId && $pageId) {
                    $conn = ChannelConnection::where(function ($q) use ($pageId) {
                        $q->where('identifier', $pageId)
                          ->orWhereJsonContains('credentials->page_id', $pageId);
                    })->first();
                    $tenantId = $conn?->tenant_id;
                }
                if (!$tenantId) {
                    $acc = MetaAdAccount::whereNotNull('access_token')->first();
                    $tenantId = $acc?->tenant_id;
                }
            }

            if (!$tenantId) {
                Log::warning("processLeadgenWebhook: Could not resolve tenant for leadgen_id {$leadgenId}");
                return null;
            }

            $metaAd = MetaAd::where('tenant_id', $tenantId)->where('meta_ad_id', $adId)->first();
            $adAccount = $metaAd?->adSet?->campaign?->adAccount 
                ?? MetaAdAccount::where('tenant_id', $tenantId)->first();

            // Fetch official lead details from Meta Graph API
            $leadDetails = $this->fetchLeadDetails($leadgenId, $adAccount, $tenantId);

            $fieldData = $leadDetails['field_data'] ?? [];
            $extracted = [];
            foreach ($fieldData as $fd) {
                $fn = strtolower($fd['name'] ?? '');
                $val = $fd['values'][0] ?? null;
                $extracted[$fn] = $val;
            }

            $phone = $extracted['phone_number'] ?? $extracted['phone'] ?? null;
            $cleanPhone = $phone ? preg_replace('/[^0-9+]/', '', (string)$phone) : null;
            $email = $extracted['email'] ?? null;
            $fullName = $extracted['full_name'] ?? trim(($extracted['first_name'] ?? '') . ' ' . ($extracted['last_name'] ?? ''));

            // Upsert Contact in CRM
            $contact = null;
            if ($cleanPhone) {
                $contact = Contact::where('tenant_id', $tenantId)->where('phone', $cleanPhone)->first();
            }
            if (!$contact && $email) {
                $contact = Contact::where('tenant_id', $tenantId)->where('email', $email)->first();
            }
            if (!$contact) {
                $nameParts = explode(' ', trim($fullName ?: 'Meta Lead'), 2);
                $contact = Contact::create([
                    'tenant_id' => $tenantId,
                    'first_name' => $nameParts[0] ?: 'Meta',
                    'last_name' => $nameParts[1] ?? 'Lead',
                    'phone' => $cleanPhone ?: null,
                    'email' => $email ?: null,
                    'lifecycle_stage' => 'lead',
                    'tags' => ['meta-ads', 'lead-form'],
                    'custom_fields' => $extracted,
                ]);
            } else {
                $existingTags = is_array($contact->tags) ? $contact->tags : [];
                if (!in_array('meta-ads', $existingTags)) {
                    $existingTags[] = 'meta-ads';
                    $contact->tags = $existingTags;
                    $contact->save();
                }
            }

            // Upsert MetaAdLead record
            $lead = MetaAdLead::updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'meta_lead_id' => $leadgenId,
                ],
                [
                    'meta_ad_id' => $metaAd?->id,
                    'meta_form_id' => $formId ?: null,
                    'contact_id' => $contact->id,
                    'form_data' => array_merge($changeValue, $leadDetails ?? []),
                    'status' => 'SYNCED_TO_CRM',
                ]
            );

            // If ad has linked flow, trigger it
            if ($metaAd?->linked_flow_id && $contact) {
                $linkedFlow = $metaAd->linkedFlow;
                if ($linkedFlow && $linkedFlow->publishedVersion) {
                    $version = $linkedFlow->publishedVersion;
                    $triggerNode = $version->definition['nodes'][0] ?? null;
                    $execution = FlowExecution::create([
                        'tenant_id' => $tenantId,
                        'flow_version_id' => $version->id,
                        'contact_id' => $contact->id,
                        'status' => 'running',
                        'current_node_id' => $triggerNode ? $triggerNode['id'] : 'trigger_1',
                        'context' => [
                            'variables' => [
                                'lead_id' => $lead->id,
                                'meta_lead_id' => $leadgenId,
                                'ad_id' => $metaAd->meta_ad_id,
                                'form_id' => $formId,
                                'full_name' => $fullName,
                                'email' => $email,
                                'phone' => $cleanPhone,
                            ],
                            'loop_count' => []
                        ]
                    ]);
                    app(\App\Services\Flow\FlowRunner::class)->execute($execution);
                }
            }

            // Increment leads count in today's telemetry
            $today = Carbon::today()->toDateString();
            MetaAdInsight::where('tenant_id', $tenantId)
                ->where('date', $today)
                ->when($metaAd, fn($q) => $q->where('meta_ad_id', $metaAd->id))
                ->increment('leads_count');

            return $lead;
        } catch (Exception $e) {
            Log::error("processLeadgenWebhook error: {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Synchronize all historical and active leads from Meta Graph API for an Ad Account.
     * Endpoints: GET /{ad_id}/leads
     */
    public function syncLeadsFromMeta(MetaAdAccount $adAccount): array
    {
        $token = $this->resolveAccessToken($adAccount);
        if (empty($token)) {
            return ['success' => false, 'error' => 'No active Meta access token found.', 'leads_synced' => 0];
        }

        try {
            $leadsSynced = 0;
            $ads = MetaAd::where('tenant_id', $adAccount->tenant_id)
                ->whereHas('adSet.campaign', fn($q) => $q->where('meta_ad_account_id', $adAccount->id))
                ->whereNotNull('meta_ad_id')
                ->get();

            foreach ($ads as $ad) {
                $response = Http::timeout(20)->get("{$this->baseUrl}/{$this->apiVersion}/{$ad->meta_ad_id}/leads", [
                    'fields' => 'id,created_time,ad_id,ad_name,form_id,field_data',
                    'access_token' => $token,
                    'limit' => 100,
                ]);

                if (!$response->successful()) {
                    continue;
                }

                $leadItems = $response->json()['data'] ?? [];
                foreach ($leadItems as $item) {
                    $leadId = (string) ($item['id'] ?? '');
                    if (empty($leadId)) continue;

                    $formId = $item['form_id'] ?? null;
                    $fieldData = $item['field_data'] ?? [];
                    $extracted = [];
                    foreach ($fieldData as $fd) {
                        $fn = strtolower($fd['name'] ?? '');
                        $val = $fd['values'][0] ?? null;
                        $extracted[$fn] = $val;
                    }

                    $phone = $extracted['phone_number'] ?? $extracted['phone'] ?? null;
                    $cleanPhone = $phone ? preg_replace('/[^0-9+]/', '', (string)$phone) : null;
                    $email = $extracted['email'] ?? null;
                    $fullName = $extracted['full_name'] ?? trim(($extracted['first_name'] ?? '') . ' ' . ($extracted['last_name'] ?? ''));

                    // Upsert Contact in CRM
                    $contact = null;
                    if ($cleanPhone) {
                        $contact = Contact::where('tenant_id', $adAccount->tenant_id)->where('phone', $cleanPhone)->first();
                    }
                    if (!$contact && $email) {
                        $contact = Contact::where('tenant_id', $adAccount->tenant_id)->where('email', $email)->first();
                    }
                    if (!$contact) {
                        $nameParts = explode(' ', trim($fullName ?: 'Meta Lead'), 2);
                        $contact = Contact::create([
                            'tenant_id' => $adAccount->tenant_id,
                            'first_name' => $nameParts[0] ?: 'Meta',
                            'last_name' => $nameParts[1] ?? 'Lead',
                            'phone' => $cleanPhone ?: null,
                            'email' => $email ?: null,
                            'lifecycle_stage' => 'lead',
                            'tags' => ['meta-ads', 'lead-form'],
                            'custom_fields' => $extracted,
                        ]);
                    }

                    MetaAdLead::updateOrCreate(
                        [
                            'tenant_id' => $adAccount->tenant_id,
                            'meta_lead_id' => $leadId,
                        ],
                        [
                            'meta_ad_id' => $ad->id,
                            'meta_form_id' => $formId,
                            'contact_id' => $contact->id,
                            'form_data' => $item,
                            'status' => 'SYNCED_TO_CRM',
                            'created_at' => !empty($item['created_time']) ? Carbon::parse($item['created_time']) : now(),
                        ]
                    );

                    $leadsSynced++;
                }
            }

            return [
                'success' => true,
                'leads_synced' => $leadsSynced,
            ];
        } catch (Exception $e) {
            Log::error("syncLeadsFromMeta error: {$e->getMessage()}");
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'leads_synced' => 0,
            ];
        }
    }

    /**
     * Record a captured lead from an inbound Click-to-WhatsApp (CTWA) message with referral metadata.
     */
    public function recordClickToWhatsAppLead(Message $message, Conversation $conversation, Contact $contact, array $referral): ?MetaAdLead
    {
        try {
            $sourceId = $referral['source_id'] ?? null;
            if (empty($sourceId)) return null;

            $metaAd = MetaAd::where('tenant_id', $contact->tenant_id)
                ->where('meta_ad_id', $sourceId)
                ->first();

            $leadKey = 'ctwa_' . $contact->id . '_' . $sourceId;

            $lead = MetaAdLead::updateOrCreate(
                [
                    'tenant_id' => $contact->tenant_id,
                    'meta_lead_id' => $leadKey,
                ],
                [
                    'meta_ad_id' => $metaAd?->id,
                    'meta_form_id' => null,
                    'contact_id' => $contact->id,
                    'form_data' => [
                        'source' => 'click_to_whatsapp',
                        'referral' => $referral,
                        'headline' => $referral['headline'] ?? $metaAd?->headline ?? 'Click-to-WhatsApp Ad',
                        'body' => $referral['body'] ?? $metaAd?->primary_text ?? $message->body,
                        'phone' => $contact->phone,
                        'full_name' => trim("{$contact->first_name} {$contact->last_name}"),
                    ],
                    'status' => 'NEW',
                ]
            );

            // Record conversation count in today's telemetry
            if ($metaAd) {
                $today = Carbon::today()->toDateString();
                $adAccount = $metaAd->adSet?->campaign?->adAccount
                    ?? MetaAdAccount::where('tenant_id', $contact->tenant_id)->where('is_default', true)->first()
                    ?? MetaAdAccount::where('tenant_id', $contact->tenant_id)->first();

                if ($adAccount) {
                    $insight = MetaAdInsight::firstOrCreate(
                        [
                            'tenant_id' => $contact->tenant_id,
                            'meta_ad_account_id' => $adAccount->id,
                            'meta_ad_id' => $metaAd->id,
                            'date' => $today,
                        ],
                        [
                            'meta_campaign_id' => $metaAd->adSet?->meta_campaign_id,
                            'meta_ad_set_id' => $metaAd->meta_ad_set_id,
                            'impressions' => 0,
                            'reach' => 0,
                            'spend' => 0.00,
                            'clicks' => 0,
                            'conversations_started' => 0,
                            'leads_count' => 0,
                        ]
                    );

                    $insight->increment('conversations_started');
                }
            }

            return $lead;
        } catch (Exception $e) {
            Log::error("recordClickToWhatsAppLead error: {$e->getMessage()}");
            return null;
        }
    }
}
