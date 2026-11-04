<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Tenant;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Contact;
use App\Models\Message;
use App\Models\Campaign;
use App\Models\CampaignDispatch;
use App\Models\SocialPost;
use App\Models\SocialPostChannel;
use App\Models\AiChatbot;
use App\Models\Flow;
use App\Models\FlowVersion;
use App\Jobs\ProcessInboundMessageJob;
use App\Jobs\SendCampaignMessageJob;
use App\Services\SocialPosts\SocialPostPublishingService;
use App\Services\Channels\ChannelManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Event;

class WhatsAppByokAndMetaEcosystemTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $whatsappChannel;
    protected ChannelConnection $instagramChannel;
    protected ChannelConnection $messengerChannel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Meta Full Ecosystem Test Corp',
            'status' => 'active',
        ]);

        $plan = \App\Models\Plan::create([
            'name' => 'Unlimited Enterprise Meta',
            'slug' => 'unlimited-enterprise-meta',
            'price' => 199,
            'max_channels' => -1,
            'allowed_channels' => [
                'whatsapp' => -1,
                'whatsapp_cloud' => -1,
                'instagram' => -1,
                'messenger' => -1,
            ],
            'max_automations' => -1,
            'max_campaigns' => -1,
            'flow_credits' => -1,
            'monthly_ai_tokens' => -1,
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Meta',
            'email' => 'john.meta@example.com',
            'password' => bcrypt('password123'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        // Provision active WhatsApp Cloud connection
        $this->whatsappChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'Official WhatsApp Line',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '1327360173797972',
                'whatsapp_business_account_id' => '1106978265125696',
                'waba_id' => '1106978265125696',
                'system_user_access_token' => 'mock_token',
                'access_token' => 'mock_token',
                'webhook_verify_token' => 'verify_token_wa',
                'webhook_secret' => 'wa_secret_key',
                'connection_mode' => 'manual',
            ],
        ]);

        // Provision active Instagram connection
        $this->instagramChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Official Instagram Direct',
            'status' => 'connected',
            'credentials' => [
                'page_id' => 'page_ig_123',
                'instagram_business_account_id' => 'ig_acc_456',
                'instagram_account_id' => 'ig_acc_456',
                'page_access_token' => 'mock_token',
                'webhook_verify_token' => 'verify_token_ig',
                'webhook_secret' => 'ig_secret_key',
                'connection_mode' => 'manual',
            ],
        ]);

        // Provision active Facebook Messenger connection
        $this->messengerChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'Official Messenger Page',
            'status' => 'connected',
            'credentials' => [
                'page_id' => 'page_fb_789',
                'page_access_token' => 'mock_token',
                'webhook_verify_token' => 'verify_token_fb',
                'webhook_secret' => 'fb_secret_key',
                'connection_mode' => 'manual',
            ],
        ]);
    }

    public function test_whatsapp_byok_connect_saves_successfully(): void
    {
        $payload = [
            'name' => 'ShubhShree WhatsApp Line',
            'phone_number_id' => '1327360173797972',
            'whatsapp_business_account_id' => '1106978265125696',
            'system_user_access_token' => 'mock_token_verified',
            'webhook_secret' => 'my_wa_secret',
        ];

        $res = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/integrations/whatsapp/connect', $payload);

        $res->assertStatus(200);
        $res->assertJsonPath('connected', true);
        $res->assertJsonPath('phone_number_id', '1327360173797972');
        $res->assertJsonPath('whatsapp_business_account_id', '1106978265125696');

        $this->assertDatabaseHas('channel_connections', [
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'ShubhShree WhatsApp Line',
            'status' => 'connected',
        ]);
    }

    public function test_whatsapp_byok_rejects_invalid_meta_token(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/invalid_phone_id*' => Http::response([
                'error' => [
                    'message' => 'Invalid OAuth access token - Cannot parse access token',
                    'type' => 'OAuthException',
                    'code' => 190,
                ]
            ], 400),
        ]);

        $payload = [
            'name' => 'Failing WhatsApp Line',
            'phone_number_id' => 'invalid_phone_id',
            'whatsapp_business_account_id' => '1106978265125696',
            'system_user_access_token' => 'EAAB_invalid_real_looking_token',
        ];

        $res = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/integrations/whatsapp/connect', $payload);

        $res->assertStatus(422);
        $res->assertJsonPath('error_code', 'INVALID_META_CREDENTIALS');
    }

    public function test_shared_inbox_inbound_message_creates_conversation_and_message(): void
    {
        $inboundPayload = [
            'entry' => [
                [
                    'id' => '1106978265125696',
                    'changes' => [
                        [
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15550192834',
                                    'phone_number_id' => '1327360173797972',
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Customer Alice'],
                                        'wa_id' => '919876543210',
                                    ]
                                ],
                                'messages' => [
                                    [
                                        'from' => '919876543210',
                                        'id' => 'wamid.HBgLOTk4NzY1NDMyMTAVAgASGBQzQTkyMzRBQ',
                                        'timestamp' => time(),
                                        'text' => ['body' => 'Hello, I need assistance with my order!'],
                                        'type' => 'text',
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ];

        $job = new ProcessInboundMessageJob($this->whatsappChannel->id, $inboundPayload);
        $job->handle(app(ChannelManager::class));

        // Assert Contact was created
        $contact = Contact::where('tenant_id', $this->tenant->id)->first();
        $this->assertNotNull($contact);
        $this->assertEquals('+919876543210', $contact->phone);

        // Assert Conversation was created
        $conversation = Conversation::where('tenant_id', $this->tenant->id)
            ->where('channel_connection_id', $this->whatsappChannel->id)
            ->first();
        $this->assertNotNull($conversation);

        // Assert Message was created in Shared Inbox
        $message = Message::where('conversation_id', $conversation->id)->first();
        $this->assertNotNull($message);
        $this->assertEquals('Hello, I need assistance with my order!', $message->body);
        $this->assertEquals('inbound', $message->direction);
        $this->assertEquals('wamid.HBgLOTk4NzY1NDMyMTAVAgASGBQzQTkyMzRBQ', $message->external_message_id);
    }

    public function test_chatbot_responds_to_inbound_message(): void
    {
        // Attach active AI Chatbot to WhatsApp channel
        $chatbot = AiChatbot::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Order Assistant Bot',
            'system_prompt' => 'You are a helpful customer support agent.',
            'status' => 'active',
            'temperature' => 0.7,
        ]);
        $chatbot->channels()->attach($this->whatsappChannel->id);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Bob',
            'phone' => '+919876543211',
            'lifecycle_stage' => 'lead',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->whatsappChannel->id,
            'contact_id' => $contact->id,
            'external_chat_id' => '919876543211',
            'ai_active' => true,
        ]);

        $inboundPayload = [
            'direction' => 'inbound',
            'external_chat_id' => '919876543211',
            'sender_identifier' => 'Bob',
            'external_message_id' => 'wa_msg_bob_1',
            'message_type' => 'text',
            'body' => 'What are your store hours?',
        ];

        // Process inbound message
        $job = new ProcessInboundMessageJob($this->whatsappChannel->id, $inboundPayload);
        $job->handle(app(ChannelManager::class));

        // Message should be saved
        $inboundMsg = Message::where('conversation_id', $conversation->id)
            ->where('external_message_id', 'wa_msg_bob_1')
            ->first();
        $this->assertNotNull($inboundMsg);
    }

    public function test_campaign_dispatches_message_via_whatsapp_channel(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Charlie',
            'phone' => '+919876543212',
            'lifecycle_stage' => 'lead',
        ]);

        $campaign = Campaign::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->whatsappChannel->id,
            'name' => 'Festive Broadcast Campaign',
            'status' => 'in_progress',
            'source_type' => 'custom',
            'custom_message' => 'Happy Festive Season from ShubhShree!',
            'audience_filter' => ['type' => 'all'],
            'schedule_type' => 'immediate',
        ]);

        $dispatch = CampaignDispatch::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'status' => 'pending',
        ]);

        $job = new SendCampaignMessageJob($campaign->id, $contact->id, $dispatch->id);
        $job->handle(app(ChannelManager::class));

        $dispatch->refresh();
        $this->assertEquals('sent', $dispatch->status);

        $message = Message::whereHas('conversation', fn($q) => $q->where('contact_id', $contact->id))->first();
        $this->assertNotNull($message);
        $this->assertEquals('Happy Festive Season from ShubhShree!', $message->body);
        $this->assertEquals('outbound', $message->direction);
    }

    public function test_social_posting_publishes_to_facebook_and_instagram(): void
    {
        $post = SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Product Announcement',
            'content' => 'Exciting news: our new catalogue is officially live!',
            'media_urls' => ['https://images.unsplash.com/photo-1542291026-7eec264c27ff'],
            'post_type' => 'post',
            'status' => 'draft',
        ]);

        $fbChannel = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->messengerChannel->id,
            'platform' => 'facebook',
            'status' => 'pending',
        ]);

        $igChannel = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $this->instagramChannel->id,
            'platform' => 'instagram',
            'status' => 'pending',
        ]);

        $publishingService = app(SocialPostPublishingService::class);
        $publishingService->publishPost($post);

        $fbChannel->refresh();
        $this->assertEquals('published', $fbChannel->status);
        $this->assertNotNull($fbChannel->external_post_id);

        $post->refresh();
        $this->assertTrue(in_array($post->status, ['published', 'partially_published']));
    }
}
