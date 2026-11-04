<?php

namespace Tests\Feature;

use App\Contracts\ChannelProviderInterface;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Role;
use App\Models\ChannelConnection;
use App\Models\QuickReply;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Jobs\ProcessInboundMessageJob;
use App\Services\Channels\ChannelManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class QuickReplyTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $channelA;
    protected ChannelConnection $channelB;
    protected $mockDriver;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            \App\Events\MessageReceived::class,
            \App\Events\MessageStatusUpdated::class,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'QuickReply Co',
            'status' => 'active',
        ]);

        $role = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'owner',
            'display_name' => 'Owner',
            'permissions' => ['*'],
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => $role->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@quickreply.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $this->channelA = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'telegram',
            'name' => 'Channel A (Telegram)',
            'status' => 'connected',
            'credentials' => ['bot_token' => 'mock_token_a'],
        ]);

        $this->channelB = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'sms',
            'name' => 'Channel B (SMS)',
            'status' => 'connected',
            'credentials' => ['api_key' => 'mock_key_b'],
        ]);

        $this->mockDriver = new class implements ChannelProviderInterface {
            public array $sentMessages = [];

            public function sendMessage(array $credentials, array $messageData): array
            {
                $this->sentMessages[] = $messageData;
                return [
                    'external_message_id' => 'mock_out_' . uniqid(),
                    'delivery_status' => 'sent',
                    'error_message' => null,
                ];
            }

            public function verifyWebhookSignature(array $headers, string $payload, array $credentials): bool
            {
                return true;
            }

            public function normalizeInboundPayload(array $payload): array
            {
                return [
                    'external_chat_id' => (string)($payload['chat_id'] ?? 'mock_chat_123'),
                    'sender_identifier' => $payload['sender'] ?? 'Mock User',
                    'external_message_id' => (string)($payload['message_id'] ?? 'mock_in_' . uniqid()),
                    'message_type' => 'text',
                    'body' => $payload['text'] ?? '',
                    'media_url' => null,
                ];
            }

            public function normalizeStatusPayload(array $payload): array
            {
                return [];
            }
        };

        app(ChannelManager::class)->registerDriver('telegram', $this->mockDriver);
        app(ChannelManager::class)->registerDriver('sms', $this->mockDriver);
    }

    public function test_can_create_and_list_quick_replies()
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/quick-replies', [
                'name' => 'Pricing Inquiry',
                'shortcut' => '/pricing',
                'trigger_keywords' => ['pricing', 'cost', 'plans'],
                'match_type' => 'contains',
                'channel_target_type' => 'all',
                'body' => 'Our basic plan starts at $29/mo and enterprise is $99/mo.',
                'is_active' => true,
                'auto_reply_enabled' => true,
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('quick_replies', [
            'tenant_id' => $this->tenant->id,
            'name' => 'Pricing Inquiry',
            'shortcut' => '/pricing',
        ]);

        $listRes = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/quick-replies');

        $listRes->assertStatus(200);
        $listRes->assertJsonCount(1, 'quick_replies');
        $this->assertEquals(1, $listRes->json('stats.total'));
        $this->assertEquals(1, $listRes->json('stats.active'));
    }

    public function test_can_toggle_active_status()
    {
        $qr = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Support Hours',
            'shortcut' => '/hours',
            'trigger_keywords' => ['hours', 'time'],
            'match_type' => 'exact',
            'channel_target_type' => 'all',
            'body' => 'We are open 9am - 5pm UTC.',
            'is_active' => true,
            'auto_reply_enabled' => true,
        ]);

        $toggleRes = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/quick-replies/{$qr->id}/toggle-active");

        $toggleRes->assertStatus(200);
        $this->assertFalse($toggleRes->json('is_active'));
        $this->assertDatabaseHas('quick_replies', [
            'id' => $qr->id,
            'is_active' => false,
        ]);
    }

    public function test_can_filter_by_custom_channel_targeting()
    {
        $qr1 = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Telegram Only Reply',
            'shortcut' => '/tg',
            'trigger_keywords' => ['telegram'],
            'match_type' => 'contains',
            'channel_target_type' => 'custom',
            'body' => 'Hello Telegram user!',
            'is_active' => true,
            'auto_reply_enabled' => true,
        ]);
        $qr1->channels()->sync([$this->channelA->id]);

        $res = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/quick-replies?channel_id={$this->channelA->id}");

        $res->assertStatus(200);
        $this->assertCount(1, $res->json('quick_replies'));
    }

    public function test_inbound_quick_reply_triggers_on_selected_channel_only()
    {
        // Setup Quick Reply restricted exclusively to Channel A
        $qr = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Telegram Exclusive Offer',
            'shortcut' => '/tgdeal',
            'trigger_keywords' => ['deal', 'discount', 'promo'],
            'match_type' => 'contains',
            'channel_target_type' => 'custom',
            'body' => 'Use code TELEGRAM20 for 20% off!',
            'is_active' => true,
            'auto_reply_enabled' => true,
            'usage_count' => 0,
        ]);
        $qr->channels()->sync([$this->channelA->id]);

        // 1. Send inbound matching message to Channel B (SMS) - MUST NOT TRIGGER
        $jobB = new ProcessInboundMessageJob($this->channelB->id, [
            'chat_id' => '15551234567',
            'sender' => 'SMS Customer',
            'text' => 'Can I get a discount or deal?',
            'message_id' => 'sms_msg_001',
        ]);
        $jobB->handle(app(ChannelManager::class));

        // Ensure 0 outbound replies sent for Channel B conversation
        $convB = Conversation::where('channel_connection_id', $this->channelB->id)->first();
        $this->assertNotNull($convB);
        $outboundCountB = Message::where('conversation_id', $convB->id)->where('direction', 'outbound')->count();
        $this->assertEquals(0, $outboundCountB, 'Quick reply should NOT trigger on unselected Channel B.');
        $this->assertEquals(0, $qr->fresh()->usage_count);

        // 2. Send inbound matching message to Channel A (Telegram) - MUST TRIGGER
        $jobA = new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'tg_user_999',
            'sender' => 'Telegram Customer',
            'text' => 'Hi, what is the current discount deal?',
            'message_id' => 'tg_msg_001',
        ]);
        $jobA->handle(app(ChannelManager::class));

        // Ensure outbound quick reply was created and dispatched for Channel A
        $convA = Conversation::where('channel_connection_id', $this->channelA->id)->first();
        $this->assertNotNull($convA);
        $outboundMessageA = Message::where('conversation_id', $convA->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outboundMessageA, 'Quick reply should trigger on selected Channel A.');
        $this->assertEquals('Use code TELEGRAM20 for 20% off!', $outboundMessageA->body);
        $this->assertEquals('Quick Reply', $outboundMessageA->sender_identifier);
        $this->assertNotNull($outboundMessageA->external_message_id);

        // Check usage count incremented and last_used_at updated
        $refreshedQr = $qr->fresh();
        $this->assertEquals(1, $refreshedQr->usage_count);
        $this->assertNotNull($refreshedQr->last_used_at);
    }

    public function test_inbound_quick_reply_triggers_on_all_channels_when_targeted_to_all()
    {
        $qr = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'All Channel Welcome',
            'shortcut' => '/hello',
            'trigger_keywords' => ['hello', 'hey there', 'hi'],
            'match_type' => 'contains',
            'channel_target_type' => 'all',
            'body' => 'Welcome to our platform! How can we help you today?',
            'is_active' => true,
            'auto_reply_enabled' => true,
            'usage_count' => 0,
        ]);

        // Message to Channel A
        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'tg_cust_1',
            'sender' => 'Telegram User',
            'text' => 'Hey there!',
            'message_id' => 'in_1',
        ]))->handle(app(ChannelManager::class));

        // Message to Channel B
        (new ProcessInboundMessageJob($this->channelB->id, [
            'chat_id' => '15559876543',
            'sender' => 'SMS User',
            'text' => 'Hello team',
            'message_id' => 'in_2',
        ]))->handle(app(ChannelManager::class));

        $this->assertEquals(2, $qr->fresh()->usage_count);

        $outboundA = Message::whereHas('conversation', function ($q) {
            $q->where('channel_connection_id', $this->channelA->id);
        })->where('direction', 'outbound')->first();

        $outboundB = Message::whereHas('conversation', function ($q) {
            $q->where('channel_connection_id', $this->channelB->id);
        })->where('direction', 'outbound')->first();

        $this->assertNotNull($outboundA);
        $this->assertNotNull($outboundB);
        $this->assertEquals('Welcome to our platform! How can we help you today?', $outboundA->body);
        $this->assertEquals('Welcome to our platform! How can we help you today?', $outboundB->body);
    }

    public function test_inbound_quick_reply_respects_match_types()
    {
        // 1. Exact match rule
        $qrExact = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Exact Refund Rule',
            'shortcut' => '/refund',
            'trigger_keywords' => ['refund'],
            'match_type' => 'exact',
            'channel_target_type' => 'all',
            'body' => 'Please visit https://example.com/refunds to request a refund.',
            'is_active' => true,
            'auto_reply_enabled' => true,
        ]);

        // Sentence containing "refund" should NOT trigger 'exact' match
        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'user_test_exact_1',
            'sender' => 'Customer',
            'text' => 'Can you please give me a refund on order 123?',
            'message_id' => 'msg_ex_1',
        ]))->handle(app(ChannelManager::class));

        $this->assertEquals(0, $qrExact->fresh()->usage_count);

        // Exact match 'refund' should trigger
        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'user_test_exact_2',
            'sender' => 'Customer',
            'text' => 'Refund',
            'message_id' => 'msg_ex_2',
        ]))->handle(app(ChannelManager::class));

        $this->assertEquals(1, $qrExact->fresh()->usage_count);

        // 2. Starts with rule
        $qrStarts = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Starts With Track',
            'shortcut' => '/track',
            'trigger_keywords' => ['track'],
            'match_type' => 'starts_with',
            'channel_target_type' => 'all',
            'body' => 'Tracking system lookup initiated for your order.',
            'is_active' => true,
            'auto_reply_enabled' => true,
        ]);

        // Sentence not starting with 'track' should NOT trigger
        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'user_test_starts_1',
            'sender' => 'Customer',
            'text' => 'Please track my package #4412',
            'message_id' => 'msg_st_1',
        ]))->handle(app(ChannelManager::class));

        $this->assertEquals(0, $qrStarts->fresh()->usage_count);

        // Sentence starting with 'Track' should trigger
        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'user_test_starts_2',
            'sender' => 'Customer',
            'text' => 'Track package #4412',
            'message_id' => 'msg_st_2',
        ]))->handle(app(ChannelManager::class));

        $this->assertEquals(1, $qrStarts->fresh()->usage_count);
    }

    public function test_inbound_quick_reply_interpolates_contact_variables()
    {
        // Pre-create contact with specific details
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Sophia',
            'last_name' => 'Williams',
            'phone' => '+14155552671',
            'email' => 'sophia@example.test',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->channelA->id,
            'contact_id' => $contact->id,
            'external_chat_id' => 'tg_sophia_99',
            'status' => 'open',
            'ai_active' => false,
        ]);

        $qr = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Personalized Help',
            'shortcut' => '/helpme',
            'trigger_keywords' => ['help me'],
            'match_type' => 'contains',
            'channel_target_type' => 'all',
            'body' => 'Hi {first_name}, full name {name}! We will reach out to {contact.email} or {contact.phone}.',
            'is_active' => true,
            'auto_reply_enabled' => true,
        ]);

        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'tg_sophia_99',
            'sender' => 'Sophia Williams',
            'text' => 'I need help me with setup',
            'message_id' => 'in_var_1',
        ]))->handle(app(ChannelManager::class));

        $outbound = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->first();

        $this->assertNotNull($outbound);
        $this->assertEquals(
            'Hi Sophia, full name Sophia Williams! We will reach out to sophia@example.test or +14155552671.',
            $outbound->body
        );
    }

    public function test_inbound_quick_reply_does_not_fire_when_assigned_to_human_agent()
    {
        // Pre-create conversation assigned to a human agent
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Mark',
            'last_name' => 'Ruffalo',
            'phone' => '+14155550000',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->channelA->id,
            'contact_id' => $contact->id,
            'assigned_user_id' => $this->user->id, // Assigned to human agent
            'external_chat_id' => 'tg_mark_human',
            'status' => 'open',
            'ai_active' => false,
        ]);

        $qr = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Human Guard Test',
            'shortcut' => '/human',
            'trigger_keywords' => ['pricing', 'quote'],
            'match_type' => 'contains',
            'channel_target_type' => 'all',
            'body' => 'Automated reply should not send when human agent is active.',
            'is_active' => true,
            'auto_reply_enabled' => true,
        ]);

        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'tg_mark_human',
            'sender' => 'Mark Ruffalo',
            'text' => 'Can you give me a pricing quote?',
            'message_id' => 'in_human_1',
        ]))->handle(app(ChannelManager::class));

        // Verify no outbound messages were sent
        $outbound = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->count();

        $this->assertEquals(0, $outbound, 'Automated Quick Reply must NOT fire when conversation is assigned to a human agent.');
        $this->assertEquals(0, $qr->fresh()->usage_count);
    }

    public function test_inbound_quick_reply_does_not_fire_when_inactive_or_auto_reply_disabled()
    {
        // Inactive QR
        $qrInactive = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Inactive QR',
            'shortcut' => '/disabled',
            'trigger_keywords' => ['disabled_trigger'],
            'match_type' => 'contains',
            'channel_target_type' => 'all',
            'body' => 'Should not send',
            'is_active' => false,
            'auto_reply_enabled' => true,
        ]);

        // Auto-reply disabled QR (manual shortcut only)
        $qrManualOnly = QuickReply::create([
            'tenant_id' => $this->tenant->id,
            'created_by' => $this->user->id,
            'name' => 'Manual Shortcut Only',
            'shortcut' => '/manualonly',
            'trigger_keywords' => ['manual_trigger'],
            'match_type' => 'contains',
            'channel_target_type' => 'all',
            'body' => 'Should not auto reply',
            'is_active' => true,
            'auto_reply_enabled' => false,
        ]);

        // Inbound matching inactive
        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'tg_cust_dis_1',
            'sender' => 'Customer',
            'text' => 'This is disabled_trigger text',
            'message_id' => 'msg_dis_1',
        ]))->handle(app(ChannelManager::class));

        // Inbound matching manual only
        (new ProcessInboundMessageJob($this->channelA->id, [
            'chat_id' => 'tg_cust_dis_2',
            'sender' => 'Customer',
            'text' => 'This is manual_trigger text',
            'message_id' => 'msg_dis_2',
        ]))->handle(app(ChannelManager::class));

        $this->assertEquals(0, $qrInactive->fresh()->usage_count);
        $this->assertEquals(0, $qrManualOnly->fresh()->usage_count);
    }
}
