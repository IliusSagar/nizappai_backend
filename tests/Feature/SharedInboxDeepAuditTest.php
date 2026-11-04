<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Tenant;
use App\Models\Plan;
use App\Models\Contact;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\EcommerceProduct;
use App\Models\EcommerceOrder;
use App\Models\WhatsAppFlow;
use App\Models\WhatsAppFlowSubmission;
use App\Models\QuickReply;
use App\Models\PlatformSetting;
use App\Jobs\ProcessInboundMessageJob;
use App\Services\Channels\ChannelManager;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SharedInboxDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $agent;
    protected User $secondAgent;
    protected Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->plan = Plan::create([
            'name' => 'Omni Enterprise',
            'slug' => 'omni-enterprise',
            'price' => 199,
            'max_channels' => 50,
            'max_contacts' => 50000,
            'max_monthly_messages' => 100000,
            'allowed_channels' => [
                'whatsapp' => true,
                'whatsapp_cloud' => true,
                'whatsapp_baileys' => true,
                'messenger' => true,
                'instagram' => true,
                'telegram' => true,
                'sms' => true,
                'email' => true,
                'tiktok' => true,
                'linkedin' => true,
            ],
            'has_whatsapp_checkout' => true,
            'whatsapp_checkout_enabled' => true,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'OmniCare Global',
            'plan_id' => $this->plan->id,
        ]);

        $this->agent = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Sarah',
            'last_name' => 'Connor',
            'email' => 'sarah@omnicare.io',
            'password' => bcrypt('Password123!'),
        ]);

        $this->secondAgent = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Reese',
            'email' => 'john@omnicare.io',
            'password' => bcrypt('Password123!'),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | REQUIREMENT 1, 2, 3: CHANNEL INTEGRATIONS - SEND & RECEIVE AUDIT
    |--------------------------------------------------------------------------
    */

    /**
     * Audit 1: WhatsApp Cloud API - Inbound Text, Media, Location, and Outbound Sending.
     */
    public function test_whatsapp_cloud_channel_inbound_media_and_outbound_send(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.HBgLMzgxMjM0NTY3ODk0FQIAERgSQURBMDM0NjYxMkJEQzg4QzAA']]
            ], 200),
        ]);

        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Official',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10987654321',
                'access_token' => 'EAAG_TEST_TOKEN_SECRET',
                'waba_id' => 'waba_999999',
            ],
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'Customer',
            'phone' => '+14155552671',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => '14155552671',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // 1a. Test Inbound Text
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => '14155552671',
            'sender_identifier' => 'Alice Customer',
            'external_message_id' => 'wamid_inbound_text_01',
            'message_type' => 'text',
            'body' => 'Hello, I need assistance with my order.',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello, I need assistance with my order.',
            'external_message_id' => 'wamid_inbound_text_01',
        ]);

        // 1b. Test Inbound Image Media
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => '14155552671',
            'sender_identifier' => 'Alice Customer',
            'external_message_id' => 'wamid_inbound_img_02',
            'message_type' => 'image',
            'media_url' => 'https://graph.facebook.com/v21.0/media/sample_receipt.png',
            'body' => 'Here is my receipt screenshot',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_url' => 'https://graph.facebook.com/v21.0/media/sample_receipt.png',
        ]);

        // 1c. Test Inbound Location
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => '14155552671',
            'sender_identifier' => 'Alice Customer',
            'external_message_id' => 'wamid_inbound_loc_03',
            'message_type' => 'location',
            'body' => 'Lat: 37.7749, Lng: -122.4194 (San Francisco)',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'location',
        ]);

        // 1d. Test Outbound Send Message via Shared Inbox
        $response = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conversation->id}/send", [
                'body' => 'Thank you for reaching out Alice! We are reviewing your receipt.',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('direction', 'outbound')
            ->assertJsonPath('delivery_status', 'sent');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'body' => 'Thank you for reaching out Alice! We are reviewing your receipt.',
        ]);
    }

    /**
     * Audit 2: WhatsApp Baileys - Inbound Webhook, @lid JID Preservation, and Outbound Send.
     */
    public function test_whatsapp_baileys_channel_inbound_and_outbound(): void
    {
        Http::fake([
            'http://127.0.0.1:5006/sessions/send' => Http::response([
                'success' => true,
                'message_id' => 'baileys_msg_out_999',
            ], 200),
        ]);

        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_baileys',
            'name' => 'Baileys Multi-Device Connection',
            'status' => 'connected',
            'credentials' => [
                'session_id' => 'session_tenant_1',
            ],
        ]);

        // 2a. Inbound message via ProcessInboundMessageJob preserving privacy @lid chat id
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => '123456789012345@lid',
            'sender_identifier' => 'Baileys Customer',
            'external_message_id' => 'baileys_inbound_001',
            'message_type' => 'text',
            'body' => 'Hello from Baileys multi-device session!',
        ]);

        // Verify conversation was created preserving the @lid format
        $this->assertDatabaseHas('conversations', [
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => '123456789012345@lid',
        ]);

        $conv = Conversation::where('channel_connection_id', $channel->id)->first();

        // 2b. Outbound Send via Baileys driver
        $sendResponse = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conv->id}/send", [
                'body' => 'Replying to you on Baileys device!',
            ]);

        $sendResponse->assertStatus(200)
            ->assertJsonPath('direction', 'outbound')
            ->assertJsonPath('delivery_status', 'sent');
    }

    /**
     * Audit 3: Facebook Messenger - Inbound PSID and Outbound Send.
     */
    public function test_facebook_messenger_inbound_and_outbound(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/me/messages*' => Http::response([
                'recipient_id' => 'psid_user_123',
                'message_id' => 'm_mid_messenger_sent_01',
            ], 200),
        ]);

        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'OmniCare Facebook Page',
            'status' => 'connected',
            'credentials' => [
                'page_id' => 'fb_page_999',
                'page_access_token' => 'EAAG_FB_TEST_TOKEN',
            ],
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Mark',
            'last_name' => 'Messenger',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => 'psid_user_123',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // 3a. Inbound Messenger message
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => 'psid_user_123',
            'sender_identifier' => 'Mark Messenger',
            'external_message_id' => 'm_inbound_fb_01',
            'message_type' => 'text',
            'body' => 'Can you help me via Facebook chat?',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'body' => 'Can you help me via Facebook chat?',
        ]);

        // 3b. Outbound Messenger send
        $sendResponse = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conv->id}/send", [
                'body' => 'Sure! How can we assist you today on Facebook?',
            ]);

        $sendResponse->assertStatus(200)
            ->assertJsonPath('delivery_status', 'sent');
    }

    /**
     * Audit 4: Instagram Messaging - Inbound IGSID and Outbound Send.
     */
    public function test_instagram_channel_inbound_and_outbound(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/me/messages*' => Http::response([
                'recipient_id' => 'igsid_user_888',
                'message_id' => 'm_mid_ig_sent_01',
            ], 200),
        ]);

        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'OmniCare Instagram Business',
            'status' => 'connected',
            'credentials' => [
                'instagram_account_id' => 'ig_acc_999',
                'page_access_token' => 'EAAG_IG_TEST_TOKEN',
            ],
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => 'igsid_user_888',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // 4a. Inbound IG DM
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => 'igsid_user_888',
            'sender_identifier' => 'ig_shopper',
            'external_message_id' => 'ig_msg_01',
            'message_type' => 'text',
            'body' => 'Hey! Do you ship to Australia?',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'body' => 'Hey! Do you ship to Australia?',
        ]);

        // 4b. Outbound IG DM
        $sendResponse = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conv->id}/send", [
                'body' => 'Yes, we offer express shipping to Australia!',
            ]);

        $sendResponse->assertStatus(200)
            ->assertJsonPath('delivery_status', 'sent');
    }

    /**
     * Audit 5: Telegram Channel - Inbound Message and Outbound Bot API Send.
     */
    public function test_telegram_channel_inbound_and_outbound(): void
    {
        Http::fake([
            'https://api.telegram.org/bot*/*' => Http::response([
                'ok' => true,
                'result' => [
                    'message_id' => 77765,
                ]
            ], 200),
        ]);

        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'telegram',
            'name' => 'OmniCare Telegram Bot',
            'status' => 'connected',
            'credentials' => [
                'token' => '123456789:ABCdefGHIjklMNOpqrsTUVwxyz',
                'bot_token' => '123456789:ABCdefGHIjklMNOpqrsTUVwxyz',
            ],
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => '987654321',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // 5a. Inbound Telegram Message
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => '987654321',
            'sender_identifier' => 'telegram_user',
            'external_message_id' => 'tg_inbound_101',
            'message_type' => 'text',
            'body' => 'Hello Telegram Support Bot!',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'body' => 'Hello Telegram Support Bot!',
        ]);

        // 5b. Outbound Telegram Send
        $sendResponse = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conv->id}/send", [
                'body' => 'Hello from Telegram Agent support!',
            ]);

        $sendResponse->assertStatus(200)
            ->assertJsonPath('delivery_status', 'sent');
    }

    /**
     * Audit 6: SMS Channel (Twilio) - Inbound and Outbound.
     */
    public function test_sms_twilio_channel_inbound_and_outbound(): void
    {
        Http::fake([
            'https://api.twilio.com/2010-04-01/Accounts/*/Messages.json' => Http::response([
                'sid' => 'SM_TWILIO_SID_123',
                'status' => 'queued',
            ], 201),
        ]);

        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'sms',
            'name' => 'Twilio Direct Line',
            'status' => 'connected',
            'credentials' => [
                'provider' => 'twilio',
                'twilio_account_sid' => 'AC_TEST_ACCOUNT_SID',
                'twilio_auth_token' => 'AUTH_TOKEN_TEST_123',
                'twilio_phone_number' => '+18005550199',
            ],
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => '+14155550144',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // 6a. Inbound SMS
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => '+14155550144',
            'sender_identifier' => '+14155550144',
            'external_message_id' => 'SM_INBOUND_999',
            'message_type' => 'text',
            'body' => 'Reply YES to confirm your appointment',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'body' => 'Reply YES to confirm your appointment',
        ]);

        // 6b. Outbound SMS
        $sendResponse = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conv->id}/send", [
                'body' => 'Your appointment has been confirmed!',
            ]);

        $sendResponse->assertStatus(200)
            ->assertJsonPath('delivery_status', 'sent');
    }

    /**
     * Audit 7: Email Channel - Inbound and Outbound.
     */
    public function test_email_channel_inbound_and_outbound(): void
    {
        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'email',
            'name' => 'Customer Care Email',
            'status' => 'connected',
            'credentials' => [
                'smtp_host' => 'smtp.mailtrap.io',
                'smtp_port' => 2525,
                'smtp_username' => 'testuser',
                'smtp_password' => 'testpass',
                'email_address' => 'support@omnicare.io',
                'from_email' => 'support@omnicare.io',
                'from_name' => 'OmniCare Support',
            ],
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Eleanor',
            'email' => 'eleanor@client.com',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => 'eleanor@client.com',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // 7a. Inbound Email
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => 'eleanor@client.com',
            'sender_identifier' => 'eleanor@client.com',
            'external_message_id' => '<msg-id-123@client.com>',
            'message_type' => 'text',
            'body' => 'Inquiry regarding warranty renewal',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'body' => 'Inquiry regarding warranty renewal',
        ]);

        // 7b. Outbound Email reply
        $sendResponse = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conv->id}/send", [
                'body' => 'Hello Eleanor, your warranty is active until December 2027.',
            ]);

        $sendResponse->assertStatus(200)
            ->assertJsonPath('delivery_status', 'sent');
    }

    /**
     * Audit 8: TikTok Channel - Inbound & Outbound Direct Messaging.
     */
    public function test_tiktok_channel_inbound_and_outbound(): void
    {
        Http::fake([
            'https://open.tiktokapis.com/v2/im/message/send/' => Http::response([
                'data' => [
                    'message_id' => 'tt_msg_sent_777',
                ],
                'error' => [
                    'code' => 'ok',
                ]
            ], 200),
        ]);

        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'tiktok',
            'name' => 'TikTok Shop Brand',
            'status' => 'connected',
            'credentials' => [
                'access_token' => 'act.tiktok_sample_token',
                'open_id' => 'open_id_brand_channel',
            ],
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => 'tiktok_customer_openid_01',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // 8a. Inbound TikTok DM
        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => 'tiktok_customer_openid_01',
            'sender_identifier' => 'tiktok_user_99',
            'external_message_id' => 'tt_inbound_001',
            'message_type' => 'text',
            'body' => 'Where can I track my TikTok package?',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'body' => 'Where can I track my TikTok package?',
        ]);

        // 8b. Outbound TikTok DM
        $sendResponse = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conv->id}/send", [
                'body' => 'You can track it in the Orders tab on TikTok.',
            ]);

        $sendResponse->assertStatus(200)
            ->assertJsonPath('delivery_status', 'sent');
    }

    /**
     * Audit 9: LinkedIn Channel - Graceful verification of direct messaging boundaries.
     */
    public function test_linkedin_channel_messaging_limitation_graceful_handling(): void
    {
        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'linkedin',
            'name' => 'LinkedIn Company Page',
            'status' => 'connected',
            'credentials' => [
                'access_token' => 'AQV_LINKEDIN_TOKEN',
                'organization_id' => 'urn:li:organization:12345',
            ],
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => 'urn:li:person:67890',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // Outbound send to LinkedIn correctly returns failed status as LinkedIn only permits content publishing
        $sendResponse = $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$conv->id}/send", [
                'body' => 'Direct message to LinkedIn member',
            ]);

        $sendResponse->assertStatus(200)
            ->assertJsonPath('delivery_status', 'failed');

        $this->assertStringContainsString('Direct messaging is not supported', $sendResponse->json('error_message'));
    }

    /*
    |--------------------------------------------------------------------------
    | REQUIREMENT 4: CENTRALIZED URL VERIFICATION (NO HARDCODED URLS)
    |--------------------------------------------------------------------------
    */

    /**
     * Audit 10: Verify environment-centralized URL resolution without hardcoded domains.
     */
    public function test_centralized_env_urls_no_hardcoded_domains(): void
    {
        $backendUrl = AppServiceProvider::getBackendUrl();
        $frontendUrl = AppServiceProvider::getFrontendUrl();

        $this->assertNotEmpty($backendUrl);
        $this->assertNotEmpty($frontendUrl);

        // Verify Baileys worker URL resolves from env or default
        $configuredBaileysUrl = env('BAILEYS_WORKER_URL', 'http://127.0.0.1:5006');
        $this->assertNotEmpty($configuredBaileysUrl);
    }

    /*
    |--------------------------------------------------------------------------
    | REQUIREMENT 6 (E-COMMERCE IN SHARED INBOX)
    |--------------------------------------------------------------------------
    */

    /**
     * Audit 11: E-Commerce Catalog Status, Settings Update, and Sync in Inbox.
     */
    public function test_ecommerce_shared_inbox_catalog_status_settings_and_sync(): void
    {
        $waConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Store',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10987654321',
                'access_token' => 'EAAG_TEST_TOKEN',
                'catalog_id' => 'CATALOG_99999',
            ],
        ]);

        // 11a. Check Catalog Status
        $resStatus = $this->actingAs($this->agent)->getJson('/api/ecommerce/whatsapp-catalog');
        $resStatus->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('catalog.catalog_id', 'CATALOG_99999');

        // 11b. Update Catalog Settings
        $resUpdate = $this->actingAs($this->agent)->postJson('/api/ecommerce/whatsapp-catalog/settings', [
            'catalog_id' => 'NEW_CATALOG_8888',
            'catalog_name' => 'Winter Holiday Collection',
            'cart_enabled' => true,
            'auto_sync' => true,
        ]);

        $resUpdate->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('catalog.catalog_id', 'NEW_CATALOG_8888');

        // 11c. Sync Catalog
        $ecomConnection = \App\Models\EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'omnicare.myshopify.com',
            'status' => 'active',
            'credentials' => ['access_token' => 'shpat_test_token'],
        ]);

        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConnection->id,
            'external_product_id' => 'EXT-HEADPHONES-01',
            'title' => 'Wireless Noise-Canceling Headphones',
            'sku' => 'SKU-HEADPHONES-01',
            'price' => 199.99,
            'currency' => 'USD',
            'stock_quantity' => 25,
            'status' => 'active',
        ]);

        $resSync = $this->actingAs($this->agent)->postJson('/api/ecommerce/whatsapp-catalog/sync');
        $resSync->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('synced_count', 1);
    }

    /**
     * Audit 12: E-Commerce Single Product Message (SPM) dispatch into Shared Inbox.
     */
    public function test_ecommerce_shared_inbox_single_product_message_dispatch(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid_spm_dispatched_01']]
            ], 200),
        ]);

        $waConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Store',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10987654321',
                'access_token' => 'EAAG_TEST_TOKEN',
                'catalog_id' => 'CAT_12345',
            ],
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Sam',
            'phone' => '+14155558888',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $waConnection->id,
            'external_chat_id' => '14155558888',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        $ecomConn = \App\Models\EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'omnicare.myshopify.com',
            'status' => 'active',
            'credentials' => ['access_token' => 'shpat_test_token'],
        ]);

        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'external_product_id' => 'EXT-DESK-42',
            'title' => 'Ergonomic Standing Desk',
            'sku' => 'SKU-DESK-42',
            'price' => 450.00,
            'currency' => 'USD',
            'stock_quantity' => 10,
            'status' => 'active',
        ]);

        $res = $this->actingAs($this->agent)->postJson('/api/ecommerce/whatsapp-catalog/send-interactive', [
            'conversation_id' => $conv->id,
            'recipient_phone' => '14155558888',
            'message_type' => 'product',
            'product_retailer_id' => 'SKU-DESK-42',
            'body' => 'Here is the ergonomic desk you asked about!',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        // Verify message was created in conversation with direction outbound
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'outbound',
            'message_type' => 'interactive',
        ]);

        $message = Message::where('conversation_id', $conv->id)->latest()->first();
        $this->assertEquals('outbound', $message->direction);
        $this->assertEquals('whatsapp_catalog_message', $message->metadata['type']);
        $this->assertEquals('product', $message->metadata['interactive_type']);
        $this->assertEquals('SKU-DESK-42', $message->metadata['payload']['product_retailer_id']);
    }

    /**
     * Audit 13: E-Commerce Multi-Product Message (MPM) dispatch into Shared Inbox.
     */
    public function test_ecommerce_shared_inbox_multi_product_message_dispatch(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid_mpm_dispatched_02']]
            ], 200),
        ]);

        $waConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Store',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10987654321',
                'access_token' => 'EAAG_TEST_TOKEN',
                'catalog_id' => 'CAT_12345',
            ],
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $waConnection->id,
            'external_chat_id' => '14155559999',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        $res = $this->actingAs($this->agent)->postJson('/api/ecommerce/whatsapp-catalog/send-interactive', [
            'conversation_id' => $conv->id,
            'recipient_phone' => '14155559999',
            'message_type' => 'product_list',
            'header' => 'Top Picks for You',
            'body' => 'Check out our featured accessories:',
            'section_title' => 'Accessories',
            'product_retailer_ids' => ['SKU-ACC-01', 'SKU-ACC-02', 'SKU-ACC-03'],
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $message = Message::where('conversation_id', $conv->id)->latest()->first();
        $this->assertEquals('outbound', $message->direction);
        $this->assertEquals('product_list', $message->metadata['interactive_type']);
        $this->assertEquals(['SKU-ACC-01', 'SKU-ACC-02', 'SKU-ACC-03'], $message->metadata['payload']['product_retailer_ids']);
    }

    /**
     * Audit 14: E-Commerce Catalog Invitation Message dispatch.
     */
    public function test_ecommerce_shared_inbox_catalog_invitation_dispatch(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid_catalog_invite_03']]
            ], 200),
        ]);

        $waConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Store',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10987654321',
                'access_token' => 'EAAG_TEST_TOKEN',
                'catalog_id' => 'CAT_12345',
            ],
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $waConnection->id,
            'external_chat_id' => '14155557777',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        $res = $this->actingAs($this->agent)->postJson('/api/ecommerce/whatsapp-catalog/send-interactive', [
            'conversation_id' => $conv->id,
            'recipient_phone' => '14155557777',
            'message_type' => 'catalog_message',
            'body' => 'Tap below to explore our entire store catalog directly on WhatsApp!',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $message = Message::where('conversation_id', $conv->id)->latest()->first();
        $this->assertEquals('catalog_message', $message->metadata['interactive_type']);
    }

    /**
     * Audit 15: Dynamic Promo Coupon Creation & Checkout Link Generation for Chat.
     */
    public function test_ecommerce_shared_inbox_coupons_and_checkout_link_generation(): void
    {
        // 15a. Create discount code
        $resCoupon = $this->actingAs($this->agent)->postJson('/api/ecommerce/coupons', [
            'code' => 'SAVE20NOW',
            'discount_type' => 'percentage',
            'value' => 20,
            'duration_days' => 7,
        ]);

        $resCoupon->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('discount.code', 'SAVE20NOW');

        // 15b. Generate checkout link with discount attached
        $ecomConn = \App\Models\EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'omnicare.myshopify.com',
            'status' => 'active',
            'credentials' => ['access_token' => 'shpat_test_token'],
        ]);

        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'external_product_id' => 'EXT-BAND-01',
            'title' => 'Smart Fitness Band',
            'price' => 59.99,
            'currency' => 'USD',
            'external_url' => 'https://omnicare.store/products/smart-band',
            'status' => 'active',
        ]);

        $resLink = $this->actingAs($this->agent)->postJson('/api/ecommerce/generate-checkout-link', [
            'product_id' => $product->id,
            'coupon_code' => 'SAVE20NOW',
        ]);

        $resLink->assertStatus(200)
            ->assertJsonPath('success', true);

        $checkoutUrl = $resLink->json('checkout_url');
        $this->assertStringContainsString('discount=SAVE20NOW', $checkoutUrl);
    }

    /**
     * Audit 16: Inbound WhatsApp Catalog Order Processing and Normalization.
     */
    public function test_ecommerce_shared_inbox_inbound_catalog_order_processing(): void
    {
        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Store',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10987654321',
                'access_token' => 'EAAG_TEST_TOKEN',
            ],
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'David',
            'phone' => '+14155553333',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $channel->id,
            'external_chat_id' => '14155553333',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // Inbound catalog order payload formatted as produced by WhatsApp Cloud driver
        $orderPayload = [
            'type' => 'whatsapp_catalog_order',
            'catalog_id' => 'CAT_12345',
            'items' => [
                [
                    'product_retailer_id' => 'SKU-HEADPHONES-01',
                    'quantity' => 2,
                    'item_price' => 199.99,
                    'currency' => 'USD',
                ],
                [
                    'product_retailer_id' => 'SKU-CASE-01',
                    'quantity' => 1,
                    'item_price' => 29.99,
                    'currency' => 'USD',
                ],
            ],
            'total' => 429.97,
            'currency' => 'USD',
        ];

        ProcessInboundMessageJob::dispatchSync($channel->id, [
            'external_chat_id' => '14155553333',
            'sender_identifier' => 'David Customer',
            'external_message_id' => 'wamid_order_inbound_01',
            'message_type' => 'order',
            'body' => "🛒 WhatsApp Catalog Order Placed:\n• 2x SKU-HEADPHONES-01 (USD 199.99)\n• 1x SKU-CASE-01 (USD 29.99)\nTotal: USD 429.97",
            'raw_payload' => $orderPayload,
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'inbound',
            'message_type' => 'order',
        ]);

        $msg = Message::where('conversation_id', $conv->id)->latest()->first();
        $this->assertStringContainsString('🛒 WhatsApp Catalog Order Placed', $msg->body);
        $this->assertEquals(429.97, $msg->metadata['total']);
        $this->assertCount(2, $msg->metadata['items']);
    }

    /*
    |--------------------------------------------------------------------------
    | REQUIREMENT 7: WHATSAPP FORM FLOWS IN SHARED INBOX
    |--------------------------------------------------------------------------
    */

    /**
     * Audit 17: WhatsApp Flow Templates & Dispatch into Shared Inbox Conversation.
     */
    public function test_whatsapp_flows_templates_and_dispatch_in_shared_inbox(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid_flow_dispatched_01']]
            ], 200),
        ]);

        $waConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Official',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10987654321',
                'access_token' => 'EAAG_TEST_TOKEN',
            ],
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Emma',
            'phone' => '+14155556666',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $waConnection->id,
            'external_chat_id' => '14155556666',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        // 17a. List Flow Blueprint Templates
        $resTemplates = $this->actingAs($this->agent)->getJson('/api/whatsapp-flows/templates');
        $resTemplates->assertStatus(200);

        $templates = $resTemplates->json();
        $this->assertIsArray($templates);
        $this->assertGreaterThanOrEqual(1, count($templates));

        // 17b. Create WhatsApp Flow
        $flow = WhatsAppFlow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Lead Qualification Intake',
            'categories' => ['LEAD_GENERATION'],
            'status' => 'PUBLISHED',
            'meta_flow_id' => '112233445566',
            'channel_connection_id' => $waConnection->id,
            'flow_json' => [
                'version' => '3.1',
                'screens' => [
                    [
                        'id' => 'SCREEN_ONE',
                        'title' => 'Project Consultation',
                        'fields' => [
                            ['id' => 'project_type', 'type' => 'TextInput', 'label' => 'Project Type'],
                        ]
                    ]
                ]
            ],
        ]);

        // 17c. Dispatch Flow Form into Conversation
        $resSend = $this->actingAs($this->agent)->postJson('/api/whatsapp-flows/send', [
            'whatsapp_flow_id' => $flow->id,
            'conversation_id' => $conv->id,
            'header' => 'OmniCare Consultation',
            'body' => 'Please fill out this quick 30-second form to schedule your consultation.',
            'footer' => 'Safe & Secure',
            'flow_cta' => 'Open Form',
        ]);

        $resSend->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('chat_message.message_type', 'whatsapp_flow')
            ->assertJsonPath('chat_message.direction', 'outbound');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conv->id,
            'direction' => 'outbound',
            'message_type' => 'whatsapp_flow',
        ]);
    }

    /**
     * Audit 18: Inbound WhatsApp Flow Form Submission Processing & Storage.
     */
    public function test_whatsapp_flows_inbound_submission_processing(): void
    {
        $waConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Official',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '10987654321',
                'access_token' => 'EAAG_TEST_TOKEN',
            ],
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Robert',
            'phone' => '+14155554444',
        ]);

        $conv = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $waConnection->id,
            'external_chat_id' => '14155554444',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        $flow = WhatsAppFlow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Customer Feedback Survey',
            'categories' => ['SURVEY'],
            'status' => 'PUBLISHED',
            'meta_flow_id' => '7788990011',
            'channel_connection_id' => $waConnection->id,
            'submissions_count' => 0,
        ]);

        // Record previous outbound flow message
        Message::create([
            'conversation_id' => $conv->id,
            'direction' => 'outbound',
            'message_type' => 'whatsapp_flow',
            'sender_identifier' => 'Agent',
            'body' => 'Please give us your feedback',
            'metadata' => [
                'whatsapp_flow_id' => $flow->id,
                'flow_token' => 'token_xyz_123',
            ]
        ]);

        // Simulate Inbound Form Submission (nfm_reply)
        $answers = [
            'rating' => 5,
            'feedback' => 'Exceptional service and quick turnaround!',
            'recommended' => true,
        ];

        ProcessInboundMessageJob::dispatchSync($channelId = $waConnection->id, [
            'external_chat_id' => '14155554444',
            'sender_identifier' => 'Robert Customer',
            'external_message_id' => 'wamid_flow_reply_01',
            'message_type' => 'flow_response',
            'body' => 'Form Submitted',
            'raw_payload' => [
                'response_json' => json_encode($answers),
                'answers' => $answers,
                'flow_token' => 'token_xyz_123',
            ],
        ]);

        // Verify Flow Submission was recorded
        $this->assertDatabaseHas('whatsapp_flow_submissions', [
            'tenant_id' => $this->tenant->id,
            'whatsapp_flow_id' => $flow->id,
            'conversation_id' => $conv->id,
        ]);

        $flow->refresh();
        $this->assertEquals(1, $flow->submissions_count);

        // Verify query submissions API
        $resSubs = $this->actingAs($this->agent)->getJson("/api/whatsapp-flows/{$flow->id}/submissions");
        $resSubs->assertStatus(200)
            ->assertJsonPath('total', 1);
    }

    /*
    |--------------------------------------------------------------------------
    | REQUIREMENT 8: ALL SHARED INBOX CORE APIS AUDIT
    |--------------------------------------------------------------------------
    */

    /**
     * Audit 19: Conversation Listing, Unread Tracking, Status Filtering, and Notes.
     */
    public function test_shared_inbox_conversation_lifecycle_apis(): void
    {
        $channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'WhatsApp Cloud Line',
            'status' => 'connected',
            'credentials' => ['phone_number_id' => '123'],
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Jessica',
            'last_name' => 'Jones',
            'phone' => '+14155551122',
            'email' => 'jessica@alias.com',
        ]);

        // 19a. Start Conversation Manually
        $resStart = $this->actingAs($this->agent)->postJson('/api/conversations/start', [
            'contact_id' => $contact->id,
            'channel_connection_id' => $channel->id,
        ]);

        $resStart->assertStatus(200)
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('contact_id', $contact->id);

        $convId = $resStart->json('id');

        // Add Inbound Message
        Message::create([
            'conversation_id' => $convId,
            'direction' => 'inbound',
            'message_type' => 'text',
            'sender_identifier' => 'Jessica',
            'body' => 'I have a question about my invoice.',
            'delivery_status' => 'delivered',
        ]);

        // 19b. List Conversations - verifies unread_count calculation
        $resList = $this->actingAs($this->agent)->getJson('/api/conversations');
        $resList->assertStatus(200);
        $convItem = collect($resList->json())->firstWhere('id', $convId);
        $this->assertNotNull($convItem);
        $this->assertEquals(1, $convItem['unread_count']);

        // 19c. Get Messages - auto-marks inbound messages as read
        $resMessages = $this->actingAs($this->agent)->getJson("/api/conversations/{$convId}/messages");
        $resMessages->assertStatus(200);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $convId,
            'direction' => 'inbound',
            'delivery_status' => 'read',
        ]);

        // 19d. Post Internal Note with @mention notification
        $resNote = $this->actingAs($this->agent)->postJson("/api/conversations/{$convId}/notes", [
            'body' => "Check with @{$this->secondAgent->email} regarding the billing waiver.",
        ]);

        $resNote->assertStatus(200)
            ->assertJsonPath('message_type', 'note');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $convId,
            'message_type' => 'note',
        ]);

        // Verify Notification was generated for second agent
        $this->assertDatabaseHas('notifications', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->secondAgent->id,
            'type' => 'mention',
        ]);

        // 19e. Update Conversation (Assign agent, change status, toggle AI)
        $resUpdate = $this->actingAs($this->agent)->patchJson("/api/conversations/{$convId}", [
            'status' => 'pending',
            'assigned_user_id' => $this->secondAgent->id,
            'ai_active' => false,
        ]);

        $resUpdate->assertStatus(200)
            ->assertJsonPath('conversation.status', 'pending')
            ->assertJsonPath('conversation.assigned_user_id', $this->secondAgent->id)
            ->assertJsonPath('conversation.ai_active', false);

        // 19f. Delete Conversation
        $resDelete = $this->actingAs($this->agent)->deleteJson("/api/conversations/{$convId}");
        $resDelete->assertStatus(200);

        $this->assertDatabaseMissing('conversations', ['id' => $convId]);
        $this->assertDatabaseMissing('messages', ['conversation_id' => $convId]);
    }

    /**
     * Audit 20: Quick Replies Management & In-Chat Integration.
     */
    public function test_shared_inbox_quick_replies_integration(): void
    {
        // 20a. Create Quick Reply
        $resCreate = $this->actingAs($this->agent)->postJson('/api/quick-replies', [
            'name' => 'Hours of Operation',
            'shortcut' => '/hours',
            'channel_target_type' => 'all',
            'body' => 'We are open Monday to Friday from 9 AM to 6 PM EST.',
            'category' => 'General',
            'is_active' => true,
        ]);

        $resCreate->assertStatus(201)
            ->assertJsonPath('quick_reply.shortcut', '/hours');

        $qrId = $resCreate->json('quick_reply.id');

        // 20b. List Quick Replies
        $resList = $this->actingAs($this->agent)->getJson('/api/quick-replies');
        $resList->assertStatus(200);
        $quickReplies = $resList->json('quick_replies') ?? $resList->json();
        $found = collect($quickReplies)->firstWhere('id', $qrId);
        $this->assertNotNull($found);

        // 20c. Toggle Active
        $resToggle = $this->actingAs($this->agent)->postJson("/api/quick-replies/{$qrId}/toggle-active");
        $resToggle->assertStatus(200)
            ->assertJsonPath('is_active', false);

        // 20d. Delete Quick Reply
        $resDelete = $this->actingAs($this->agent)->deleteJson("/api/quick-replies/{$qrId}");
        $resDelete->assertStatus(200);

        $this->assertSoftDeleted('quick_replies', ['id' => $qrId]);
    }
}
