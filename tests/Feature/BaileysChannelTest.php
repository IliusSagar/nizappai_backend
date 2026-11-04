<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\Tenant;
use App\Models\User;
use App\Events\WhatsAppBaileysQrCodeEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BaileysChannelTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Corp',
        ]);

        $this->user = User::create([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@acme.com',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
        ]);
    }

    /**
     * Test starting/connecting a Baileys channel connection.
     */
    public function test_baileys_connect_provisions_connection_and_notifies_worker()
    {
        Http::fake([
            '*/sessions/start' => Http::response(['success' => true], 200),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/integrations/baileys/connect', [
            'name' => 'Unofficial Dev Phone',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure(['id', 'name', 'status', 'webhook_verify_token']);

        $connection = ChannelConnection::first();
        $this->assertNotNull($connection);
        $this->assertEquals('whatsapp_baileys', $connection->channel_type);
        $this->assertEquals('disconnected', $connection->status);
        $this->assertEquals('Unofficial Dev Phone', $connection->name);
        $this->assertArrayHasKey('webhook_verify_token', $connection->decrypted_credentials);
    }

    /**
     * Test disconnecting deletes connection.
     */
    public function test_baileys_disconnect_notifies_worker_and_deletes()
    {
        Http::fake([
            '*/sessions/stop' => Http::response(['success' => true], 200),
        ]);

        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'connected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        $response = $this->actingAs($this->user)->deleteJson('/api/integrations/baileys/disconnect');

        $response->assertStatus(200);
        $this->assertNull(ChannelConnection::find($connection->id));
    }

    /**
     * Test worker status webhook.
     */
    public function test_worker_webhook_updates_status()
    {
        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'disconnected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        // Connected status update
        $response = $this->postJson('/api/integrations/baileys/webhook', [
            'connection_id' => $connection->id,
            'event' => 'connected',
        ], [
            'X-Baileys-Token' => 'my-token'
        ]);

        $response->assertStatus(200);
        $connection->refresh();
        $this->assertEquals('connected', $connection->status);

        // Disconnected status update
        $response = $this->postJson('/api/integrations/baileys/webhook', [
            'connection_id' => $connection->id,
            'event' => 'disconnected',
        ], [
            'X-Baileys-Token' => 'my-token'
        ]);

        $response->assertStatus(200);
        $connection->refresh();
        $this->assertEquals('disconnected', $connection->status);
    }

    /**
     * Test QR event broadcast.
     */
    public function test_worker_webhook_broadcasts_qr_events()
    {
        Event::fake([WhatsAppBaileysQrCodeEvent::class]);

        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'disconnected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        $response = $this->postJson('/api/integrations/baileys/webhook', [
            'connection_id' => $connection->id,
            'event' => 'qr',
            'qr' => 'data:image/png;base64,mockqrstr',
        ], [
            'X-Baileys-Token' => 'my-token'
        ]);

        $response->assertStatus(200);
        Event::assertDispatched(WhatsAppBaileysQrCodeEvent::class, function ($event) use ($connection) {
            return $event->connectionId === $connection->id && $event->qr === 'data:image/png;base64,mockqrstr';
        });
    }

    /**
     * Test webhook verify invalid token gets rejected.
     */
    public function test_webhook_with_invalid_token_is_unauthorized()
    {
        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'disconnected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        $response = $this->postJson('/api/integrations/baileys/webhook', [
            'connection_id' => $connection->id,
            'event' => 'connected',
        ], [
            'X-Baileys-Token' => 'wrong-token'
        ]);

        $response->assertStatus(401);
    }

    /**
     * Test WhatsAppBaileysDriver sendMessage with external_chat_id.
     */
    public function test_driver_sends_message_successfully_with_external_chat_id()
    {
        Http::fake([
            '*/sessions/send' => Http::response([
                'success' => true,
                'message_id' => 'baileys_msg_123',
            ], 200),
        ]);

        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'connected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        $driver = app(\App\Services\Channels\ChannelManager::class)->driver('whatsapp_baileys');
        $res = $driver->sendMessage($connection->decrypted_credentials, [
            'connection_id' => $connection->id,
            'external_chat_id' => '+919876543210',
            'body' => 'Hello from WhatsOmni Baileys!',
        ]);

        $this->assertEquals('sent', $res['delivery_status']);
        $this->assertEquals('baileys_msg_123', $res['external_message_id']);
        $this->assertNull($res['error_message']);
    }

    /**
     * Test WhatsAppBaileysDriver normalizes inbound phone and strips device suffixes.
     */
    public function test_driver_normalizes_inbound_phone_and_strips_device_suffix()
    {
        $driver = app(\App\Services\Channels\ChannelManager::class)->driver('whatsapp_baileys');

        // Test with device suffix :1
        $payloadWithDevice = [
            'external_chat_id' => '919876543210:1',
            'sender_identifier' => 'John Doe',
            'external_message_id' => 'msg_abc',
            'body' => 'Test message',
        ];
        $normalized = $driver->normalizeInboundPayload($payloadWithDevice);
        $this->assertEquals('919876543210', $normalized['external_chat_id']);
        $this->assertEquals('John Doe', $normalized['sender_identifier']);

        // Test with @s.whatsapp.net domain
        $payloadWithDomain = [
            'external_chat_id' => '919876543210:2@s.whatsapp.net',
            'sender_identifier' => 'Jane Doe',
            'external_message_id' => 'msg_def',
            'body' => 'Another message',
        ];
        $normalized2 = $driver->normalizeInboundPayload($payloadWithDomain);
        $this->assertEquals('919876543210', $normalized2['external_chat_id']);
    }

    /**
     * Test environment variable overrides for worker URL and secret token.
     */
    public function test_env_fallback_configuration_for_worker_url_and_secret()
    {
        putenv('BAILEYS_WORKER_URL=http://production-worker:5006/');
        putenv('BAILEYS_SECRET_TOKEN=custom_prod_secret_123');

        Http::fake([
            'http://production-worker:5006/sessions/start' => Http::response(['success' => true], 200),
            'http://production-worker:5006/sessions/send' => Http::response(['success' => true, 'message_id' => 'msg_prod_99'], 200),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/integrations/baileys/connect', [
            'name' => 'Prod Worker Channel',
        ]);

        $response->assertStatus(200);

        Http::assertSent(function ($request) {
            return $request->url() === 'http://production-worker:5006/sessions/start' &&
                   $request->header('X-Baileys-Secret')[0] === 'custom_prod_secret_123';
        });

        $connection = ChannelConnection::where('name', 'Prod Worker Channel')->first();
        $driver = app(\App\Services\Channels\ChannelManager::class)->driver('whatsapp_baileys');

        $sendRes = $driver->sendMessage($connection->decrypted_credentials, [
            'connection_id' => $connection->id,
            'external_chat_id' => '919876543210',
            'body' => 'Production test message',
        ]);

        $this->assertEquals('sent', $sendRes['delivery_status']);
        $this->assertEquals('msg_prod_99', $sendRes['external_message_id']);

        Http::assertSent(function ($request) {
            return $request->url() === 'http://production-worker:5006/sessions/send' &&
                   $request->header('X-Baileys-Secret')[0] === 'custom_prod_secret_123';
        });

        // Clean up env vars
        putenv('BAILEYS_WORKER_URL');
        putenv('BAILEYS_SECRET_TOKEN');
    }

    /**
     * Test worker webhook updates status to connecting on reconnecting event.
     */
    public function test_worker_webhook_handles_reconnecting_event()
    {
        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'connected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        $response = $this->postJson('/api/integrations/baileys/webhook', [
            'connection_id' => $connection->id,
            'event' => 'reconnecting',
            'attempt' => 3,
        ], [
            'X-Baileys-Token' => 'my-token'
        ]);

        $response->assertStatus(200);
        $connection->refresh();
        $this->assertEquals('connecting', $connection->status);
    }

    /**
     * Test WhatsAppBaileysDriver extractEvents and ProcessInboundMessageJob delivery status update.
     */
    public function test_driver_extract_events_and_status_update_via_webhook()
    {
        $driver = app(\App\Services\Channels\ChannelManager::class)->driver('whatsapp_baileys');

        // Verify status extraction
        $statusPayload = [
            'type' => 'status',
            'external_message_id' => 'baileys_msg_555',
            'delivery_status' => 'delivered',
        ];
        $events = $driver->extractEvents($statusPayload);
        $this->assertCount(1, $events);
        $this->assertEquals('status', $events[0]['type']);

        // Verify message extraction
        $msgPayload = [
            'external_chat_id' => '919876543210',
            'body' => 'Hello',
        ];
        $msgEvents = $driver->extractEvents($msgPayload);
        $this->assertCount(1, $msgEvents);
        $this->assertEquals('message', $msgEvents[0]['type']);

        // Create connection, conversation, and message in DB
        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'connected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        $conversation = \App\Models\Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $connection->id,
            'external_chat_id' => '919876543210',
            'status' => 'open',
        ]);

        $message = \App\Models\Message::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Outbound test',
            'external_message_id' => 'baileys_msg_555',
            'delivery_status' => 'sent',
        ]);

        // Process webhook status update
        $job = new \App\Jobs\ProcessInboundMessageJob($connection->id, $statusPayload);
        $job->handle(app(\App\Services\Channels\ChannelManager::class));

        $message->refresh();
        $this->assertEquals('delivered', $message->delivery_status);
    }

    /**
     * Test inbound Baileys message triggers direct AI Chatbot response.
     */
    public function test_inbound_baileys_message_triggers_ai_chatbot()
    {
        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'connected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        $chatbot = \App\Models\AiChatbot::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Sales Assistant',
            'status' => 'active',
            'provider' => 'groq',
            'model' => 'llama-3.3-70b-versatile',
            'system_prompt' => 'You are a helpful sales assistant.',
        ]);
        $chatbot->channels()->attach($connection->id);

        Http::fake([
            '*/sessions/send' => Http::response(['success' => true, 'message_id' => 'bot_reply_1'], 200),
            'https://api.groq.com/*' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'Hello! How can I assist you with our services?']]
                ]
            ], 200),
        ]);

        $inboundPayload = [
            'direction' => 'inbound',
            'external_chat_id' => '919876543210',
            'sender_identifier' => 'Customer Alice',
            'external_message_id' => 'wa_inbound_99',
            'message_type' => 'text',
            'body' => 'Hi, can you give me more pricing details?',
        ];

        $job = new \App\Jobs\ProcessInboundMessageJob($connection->id, $inboundPayload);
        $job->handle(app(\App\Services\Channels\ChannelManager::class));

        // Verify conversation was created
        $conversation = \App\Models\Conversation::where('channel_connection_id', $connection->id)->first();
        $this->assertNotNull($conversation);
        $this->assertEquals('919876543210', $conversation->external_chat_id);

        // Verify contact was created
        $contact = \App\Models\Contact::find($conversation->contact_id);
        $this->assertNotNull($contact);
        $this->assertEquals('Customer Alice', $contact->first_name);

        // Verify inbound message recorded
        $inboundMsg = \App\Models\Message::where('external_message_id', 'wa_inbound_99')->first();
        $this->assertNotNull($inboundMsg);
        $this->assertEquals('inbound', $inboundMsg->direction);

        // Verify outbound bot reply was generated and dispatched
        $outboundReply = \App\Models\Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->first();
        $this->assertNotNull($outboundReply);
        $this->assertNotEmpty($outboundReply->body);
    }

    /**
     * Test WhatsAppFlowController supports whatsapp_baileys channel.
     */
    public function test_whatsapp_flow_controller_supports_baileys_channel()
    {
        $connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Phone',
            'status' => 'connected',
            'credentials' => ['webhook_verify_token' => 'my-token'],
        ]);

        // Create flow auto-binding default Baileys channel
        $response = $this->actingAs($this->user)->postJson('/api/whatsapp-flows', [
            'name' => 'Customer Feedback Survey',
            'categories' => ['CUSTOMER_SUPPORT'],
            'ui_schema' => [
                'screens' => [
                    [
                        'id' => 'SCREEN_1',
                        'title' => 'Feedback',
                        'children' => [
                            ['type' => 'TextInput', 'name' => 'comments', 'label' => 'Comments']
                        ]
                    ]
                ]
            ]
        ]);

        $response->assertStatus(201);
        $flowId = $response->json('flow.id') ?? $response->json('data.id') ?? $response->json('id');
        $this->assertNotNull($flowId);

        $flow = \App\Models\WhatsAppFlow::find($flowId);
        $this->assertEquals($connection->id, $flow->channel_connection_id);

        // Submit flow for approval - Baileys mock bypass publishes it
        $submitRes = $this->actingAs($this->user)->postJson("/api/whatsapp-flows/{$flowId}/submit-meta");
        $submitRes->assertStatus(200);

        $flow->refresh();
        $this->assertEquals('PUBLISHED', $flow->status);
    }

    /**
     * Test that disconnected Baileys connections do not count against the plan limit.
     */
    public function test_baileys_connect_does_not_block_when_disconnected_connection_exists_under_plan_limit()
    {
        $plan = \App\Models\Plan::create([
            'name' => 'Starter Plan',
            'max_channels' => 2,
            'allowed_channels' => ['whatsapp_baileys' => 1],
            'price' => 29,
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        // Pre-existing disconnected connection (e.g. from prior unfinished pairing attempt)
        $existingDisconnected = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'status' => 'disconnected',
            'name' => 'Old Draft WhatsApp',
            'credentials' => ['webhook_verify_token' => 'test_token'],
        ]);

        Http::fake([
            '*/sessions/start' => Http::response(['success' => true], 200),
            '*/sessions/*/qr' => Http::response(['qr' => 'data:image/png;base64,mock_qr'], 200),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/integrations/baileys/connect', []);

        $response->assertStatus(200);
        $this->assertEquals($existingDisconnected->id, $response->json('id'));
        $this->assertNotEquals('CHANNEL_CAP_REACHED', $response->json('error_code'));
    }

    /**
     * Test that connected Baileys connections properly enforce the plan cap.
     */
    public function test_baileys_connect_blocks_when_connected_connection_exists_and_cap_reached()
    {
        $plan = \App\Models\Plan::create([
            'name' => 'Starter Plan',
            'max_channels' => 2,
            'allowed_channels' => ['whatsapp_baileys' => 1],
            'price' => 29,
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        // Existing active/connected connection consumes the 1 allowed slot
        ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'status' => 'connected',
            'name' => 'Active WhatsApp',
            'credentials' => ['webhook_verify_token' => 'active_token'],
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/integrations/baileys/connect', []);

        $response->assertStatus(403);
        $this->assertEquals('CHANNEL_CAP_REACHED', $response->json('error_code'));
    }
}

