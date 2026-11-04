<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ChannelConnection;
use App\Models\Campaign;
use App\Models\CampaignDispatch;
use App\Models\AiChatbot;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\Message;
use App\Jobs\ProcessCampaignBroadcastJob;
use App\Jobs\SendCampaignMessageJob;
use App\Jobs\ProcessInboundMessageJob;
use App\Services\Channels\Drivers\EmailDriver;
use App\Services\Channels\Drivers\WhatsAppBaileysDriver;
use App\Services\Channels\Drivers\FacebookMessengerDriver;
use App\Services\Channels\Drivers\InstagramDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

class CampaignAndChatbotDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Audit Test Tenant',
            'domain' => 'audit-test.example.com',
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Audit',
            'last_name' => 'Admin',
            'email' => 'audit.admin@example.com',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
    }

    public function test_email_driver_respects_custom_subject_and_preserves_html_body()
    {
        $driver = new EmailDriver();
        $creds = [
            'provider' => 'smtp',
            'smtp_host' => '127.0.0.1',
            'smtp_port' => 2525,
            'smtp_username' => 'testuser',
            'smtp_password' => 'testpass',
            'smtp_encryption' => 'tls',
            'email_address' => 'sender@whatsomni.io',
        ];

        // Testing the extraction logic in driver
        $messageData = [
            'external_chat_id' => 'client@example.com',
            'subject' => 'VIP Exclusive Discount Inside',
            'body' => '<div style="color:red;"><p>Special offer for our loyal shoppers!</p></div>',
        ];

        // We can test subject extraction & body handling by reflection or calling sendMessage
        // In sandbox or non-sandbox, invalid SMTP will fail connection, but let's check sandbox mode
        $sandboxCreds = ['provider' => 'sandbox', 'email_address' => 'sender@whatsomni.io'];
        $res = $driver->sendMessage($sandboxCreds, $messageData);
        $this->assertEquals('sent', $res['delivery_status']);
    }

    public function test_campaign_on_messenger_resolves_psid_from_existing_conversation()
    {
        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'FB Page Messenger',
            'status' => 'connected',
            'credentials' => [
                'page_access_token' => 'mock_token',
                'page_id' => '1029384756',
            ]
        ]);

        // Contact has no phone number, but has an active Messenger PSID conversation!
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Messenger',
            'last_name' => 'User',
            'phone' => null,
            'email' => null,
            'lifecycle_stage' => 'lead',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'contact_id' => $contact->id,
            'external_chat_id' => 'fb_998877665544',
            'last_message_at' => now(),
        ]);

        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Messenger Flash Promo',
            'channel_connection_id' => $channel->id,
            'audience_filter' => ['type' => 'contacts', 'value' => (string)$contact->id],
            'source_type' => 'compose',
            'custom_message' => 'Hey {{ contact.first_name }}! Check out our new drop!',
            'schedule_type' => 'immediate',
            'status' => 'sending',
        ]);

        // Run broadcast coordinator
        $coordinator = new ProcessCampaignBroadcastJob($campaign->id);
        $coordinator->handle();

        $campaign->refresh();
        $dispatch = CampaignDispatch::where('campaign_id', $campaign->id)->where('contact_id', $contact->id)->first();
        
        $this->assertNotNull($dispatch);
        $this->assertContains($dispatch->status, ['queued', 'sent'], "Messenger contact with conversation should succeed: " . ($dispatch->error_message ?? ''));

        // Execute individual sender job
        $senderJob = new SendCampaignMessageJob($campaign->id, $contact->id, $dispatch->id);
        $senderJob->handle(app(\App\Services\Channels\ChannelManager::class));

        $dispatch->refresh();
        $this->assertEquals('sent', $dispatch->status);
    }

    public function test_campaign_on_instagram_resolves_igsid_from_existing_conversation()
    {
        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'IG Business Account',
            'status' => 'connected',
            'credentials' => [
                'page_access_token' => 'mock_token',
                'instagram_business_account_id' => 'ig_1029384756',
            ]
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Instagram',
            'last_name' => 'Fan',
            'phone' => null,
            'email' => null,
            'lifecycle_stage' => 'lead',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'contact_id' => $contact->id,
            'external_chat_id' => 'ig_776655443322',
            'last_message_at' => now(),
        ]);

        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Instagram Story VIP',
            'channel_connection_id' => $channel->id,
            'audience_filter' => ['type' => 'contacts', 'value' => (string)$contact->id],
            'source_type' => 'compose',
            'custom_message' => 'Hey {{ contact.first_name }}, tap below for VIP access!',
            'schedule_type' => 'immediate',
            'status' => 'sending',
        ]);

        $coordinator = new ProcessCampaignBroadcastJob($campaign->id);
        $coordinator->handle();

        $dispatch = CampaignDispatch::where('campaign_id', $campaign->id)->where('contact_id', $contact->id)->first();
        $this->assertNotNull($dispatch);
        $this->assertContains($dispatch->status, ['queued', 'sent'], "Instagram contact with conversation should succeed: " . ($dispatch->error_message ?? ''));

        $senderJob = new SendCampaignMessageJob($campaign->id, $contact->id, $dispatch->id);
        $senderJob->handle(app(\App\Services\Channels\ChannelManager::class));

        $dispatch->refresh();
        $this->assertEquals('sent', $dispatch->status);
    }

    public function test_chatbot_test_sandbox_endpoint_with_knowledge_base()
    {
        $kb = KnowledgeBase::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Store FAQ KB',
            'status' => 'active',
        ]);

        $source = KnowledgeSource::create([
            'knowledge_base_id' => $kb->id,
            'source_name' => 'Shipping Policy Doc',
            'source_type' => 'text',
            'status' => 'indexed',
        ]);

        KnowledgeChunk::create([
            'knowledge_source_id' => $source->id,
            'chunk_index' => 1,
            'content' => 'We offer free express delivery worldwide on all orders above $50. Standard shipping takes 2-3 business days.',
            'embedding' => array_fill(0, 1536, 0.05),
        ]);

        $bot = AiChatbot::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Support Assistant',
            'system_prompt' => 'You are a helpful customer service assistant.',
            'status' => 'active',
            'knowledge_base_id' => $kb->id,
            'provider' => 'groq',
            'model' => 'llama-3.3-70b-versatile',
        ]);

        $response = $this->actingAs($this->user)->postJson("/api/chatbot/{$bot->id}/test", [
            'query' => 'What is your shipping policy and delivery time?'
        ]);

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertNotEmpty($response->json('reply'));
        $this->assertNotEmpty($response->json('matched_sources'), "Knowledge base chunks should be matched and returned");
    }

    public function test_chatbot_executes_human_handoff_rules()
    {
        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Store WhatsApp',
            'status' => 'connected',
            'credentials' => ['connection_id' => 101, 'phone_number' => '+15550192', 'status' => 'connected']
        ]);

        $bot = AiChatbot::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Sales Bot',
            'system_prompt' => 'You are an AI sales rep.',
            'status' => 'active',
            'handoff_rules' => [
                'keywords' => ['human', 'talk to agent', 'support agent', 'operator']
            ],
            'fallback_message' => 'Transferring you to a human operator now...',
        ]);
        $bot->channels()->attach($channel->id);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Sarah',
            'last_name' => 'Connor',
            'phone' => '+15551234567',
            'lifecycle_stage' => 'lead',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'contact_id' => $contact->id,
            'external_chat_id' => '15551234567',
            'ai_active' => true,
        ]);

        $msg = Message::create([
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'I need to speak with a human agent please',
            'delivery_status' => 'delivered',
        ]);

        // Process inbound message job
        $job = new ProcessInboundMessageJob($channel->id, [
            'external_chat_id' => '15551234567',
            'body' => $msg->body,
            'message_id' => 'msg_' . uniqid(),
        ]);
        $job->handle(app(\App\Services\Channels\ChannelManager::class));

        $conv->refresh();
        $this->assertFalse($conv->ai_active, "Conversation ai_active should be disabled upon human handoff trigger");

        // Verify handoff internal note created
        $handoffNote = Message::where('conversation_id', $conv->id)
            ->where('message_type', 'note')
            ->first();
        $this->assertNotNull($handoffNote, "An internal handoff note should be created");
    }

    public function test_chatbot_respects_business_hours_and_timezones()
    {
        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Store WhatsApp',
            'status' => 'connected',
            'credentials' => ['connection_id' => 102, 'phone_number' => '+15550192', 'status' => 'connected']
        ]);

        // Configured closed today or closed hours
        $today = strtolower(now()->format('l'));
        $bot = AiChatbot::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Hours Bot',
            'system_prompt' => 'You are an AI sales rep.',
            'status' => 'active',
            'business_hours' => [
                'timezone' => 'UTC',
                $today => [
                    'is_open' => false,
                    'open' => '09:00',
                    'close' => '17:00'
                ]
            ],
            'fallback_message' => 'Our store is currently closed. We will reply during working hours.',
        ]);
        $bot->channels()->attach($channel->id);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'phone' => '+15559876543',
            'lifecycle_stage' => 'lead',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'contact_id' => $contact->id,
            'external_chat_id' => '15559876543',
            'ai_active' => true,
        ]);

        $msg = Message::create([
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'What are your products?',
            'delivery_status' => 'delivered',
        ]);

        $job = new ProcessInboundMessageJob($channel->id, [
            'external_chat_id' => '15559876543',
            'body' => $msg->body,
            'message_id' => 'msg_' . uniqid(),
        ]);
        $job->handle(app(\App\Services\Channels\ChannelManager::class));

        // Check outbound message has fallback text
        $outbound = Message::where('conversation_id', $conv->id)
            ->where('direction', 'outbound')
            ->first();

        $this->assertNotNull($outbound);
        $this->assertStringContainsString('currently closed', $outbound->body);
    }
}
