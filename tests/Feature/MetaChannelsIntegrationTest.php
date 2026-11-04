<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Tenant;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PlatformSetting;
use App\Models\SocialPost;
use App\Models\SocialPostChannel;
use App\Services\Channels\ChannelManager;
use App\Services\SocialPosts\SocialPostPublishingService;
use App\Jobs\ProcessInboundMessageJob;
use App\Jobs\SendOutboundMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaChannelsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['company_name' => 'Meta Integrations Org']);
        $plan = \App\Models\Plan::create([
            'name' => 'Unlimited Enterprise',
            'slug' => 'unlimited-enterprise',
            'price' => 99,
            'max_channels' => 20,
            'allowed_channels' => [
                'whatsapp' => true,
                'whatsapp_cloud' => true,
                'instagram' => true,
                'messenger' => true,
            ],
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Meta',
            'last_name' => 'Tester',
            'email' => 'meta.tester@example.com',
            'password' => bcrypt('password123'),
        ]);

        // Configure global platform Meta credentials
        PlatformSetting::setSetting('meta_embedded_config', [
            'app_id' => '123456789012345',
            'app_secret' => 'meta_super_secret_app_key',
            'whatsapp_config_id' => 'wa_cfg_999',
            'instagram_config_id' => 'ig_cfg_888',
            'messenger_config_id' => 'fb_cfg_777',
            'verify_token' => 'meta_test_verify_token',
        ]);
    }

    /**
     * 1. Test WhatsApp Official Embedded Signup flow.
     */
    public function test_whatsapp_embedded_signup_exchange(): void
    {
        $this->actingAs($this->user);

        Http::fake([
            // 1. Code exchange endpoint (GET without redirect_uri)
            'https://graph.facebook.com/v21.0/oauth/access_token*' => Http::response([
                'access_token' => 'user_meta_access_token_abc123',
                'token_type' => 'bearer',
            ], 200),

            // 2. Debug token for granular scopes
            'https://graph.facebook.com/v21.0/debug_token*' => Http::response([
                'data' => [
                    'granular_scopes' => [
                        ['scope' => 'whatsapp_business_messaging', 'target_ids' => []],
                        ['scope' => 'whatsapp_business_management', 'target_ids' => ['waba_99887766']],
                    ]
                ]
            ], 200),

            // 3. Phone numbers query
            'https://graph.facebook.com/v21.0/waba_99887766/phone_numbers*' => Http::response([
                'data' => [
                    [
                        'id' => 'phone_id_554433',
                        'display_phone_number' => '+1 (555) 019-2834',
                        'verified_name' => 'WhatsOmni Support',
                    ]
                ]
            ], 200),

            // 4. Subscribed apps
            'https://graph.facebook.com/v21.0/waba_99887766/subscribed_apps' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->postJson('/api/integrations/whatsapp/embedded/exchange', [
            'code' => 'meta_valid_auth_code_xyz',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'connected' => true,
            'connection' => [
                'phone_number_id' => 'phone_id_554433',
                'whatsapp_business_account_id' => 'waba_99887766',
                'connection_mode' => 'embedded',
            ]
        ]);

        $connection = ChannelConnection::where('tenant_id', $this->tenant->id)
            ->where('channel_type', 'whatsapp')
            ->first();

        $this->assertNotNull($connection);
        $creds = $connection->decrypted_credentials;
        $this->assertEquals('phone_id_554433', $creds['phone_number_id']);
        $this->assertEquals('waba_99887766', $creds['whatsapp_business_account_id']);
        $this->assertEquals('waba_99887766', $creds['waba_id']);
        $this->assertEquals('user_meta_access_token_abc123', $creds['system_user_access_token']);
        $this->assertEquals('user_meta_access_token_abc123', $creds['access_token']);
        $this->assertEquals('meta_super_secret_app_key', $creds['webhook_secret']);
        $this->assertEquals('meta_super_secret_app_key', $creds['app_secret']);
    }

    /**
     * 2. Test Instagram Direct Embedded Signup flow.
     */
    public function test_instagram_embedded_signup_exchange(): void
    {
        $this->actingAs($this->user);

        Http::fake([
            // 1. Short-lived code exchange
            'https://graph.facebook.com/v21.0/oauth/access_token?client_id=*' => Http::response([
                'access_token' => 'short_lived_user_token',
            ], 200),

            // 2. Long-lived token exchange
            'https://graph.facebook.com/v21.0/oauth/access_token?grant_type=fb_exchange_token*' => Http::response([
                'access_token' => 'long_lived_user_token',
            ], 200),

            // 3. Me accounts / pages with linked Instagram Business Account
            'https://graph.facebook.com/v21.0/me/accounts*' => Http::response([
                'data' => [
                    [
                        'id' => 'fb_page_id_100',
                        'name' => 'Brand Facebook Page',
                        'access_token' => 'page_access_token_200',
                        'instagram_business_account' => [
                            'id' => 'ig_biz_id_300',
                            'username' => 'brand_official',
                        ]
                    ]
                ]
            ], 200),

            // 4. Subscribed apps
            'https://graph.facebook.com/v21.0/fb_page_id_100/subscribed_apps' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->postJson('/api/integrations/instagram/embedded/exchange', [
            'code' => 'meta_ig_auth_code',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'connected' => true,
            'connection' => [
                'instagram_business_account_id' => 'ig_biz_id_300',
                'instagram_username' => 'brand_official',
                'page_id' => 'fb_page_id_100',
                'connection_mode' => 'embedded',
            ]
        ]);

        $connection = ChannelConnection::where('tenant_id', $this->tenant->id)
            ->where('channel_type', 'instagram')
            ->first();

        $this->assertNotNull($connection);
        $creds = $connection->decrypted_credentials;
        $this->assertEquals('fb_page_id_100', $creds['page_id']);
        $this->assertEquals('page_access_token_200', $creds['page_access_token']);
        $this->assertEquals('page_access_token_200', $creds['access_token']);
        $this->assertEquals('ig_biz_id_300', $creds['instagram_business_account_id']);
        $this->assertEquals('ig_biz_id_300', $creds['instagram_account_id']);
        $this->assertEquals('meta_super_secret_app_key', $creds['app_secret']);
    }

    /**
     * 3. Test Facebook Messenger Embedded Signup flow.
     */
    public function test_messenger_embedded_signup_exchange(): void
    {
        $this->actingAs($this->user);

        Http::fake([
            // 1. Short-lived code exchange
            'https://graph.facebook.com/v21.0/oauth/access_token?client_id=*' => Http::response([
                'access_token' => 'short_lived_messenger_token',
            ], 200),

            // 2. Long-lived token exchange
            'https://graph.facebook.com/v21.0/oauth/access_token?grant_type=fb_exchange_token*' => Http::response([
                'access_token' => 'long_lived_messenger_token',
            ], 200),

            // 3. User's Facebook Pages
            'https://graph.facebook.com/v21.0/me/accounts*' => Http::response([
                'data' => [
                    [
                        'id' => 'fb_page_id_555',
                        'name' => 'Customer Care Page',
                        'access_token' => 'page_access_token_666',
                    ]
                ]
            ], 200),

            // 4. Subscribed apps
            'https://graph.facebook.com/v21.0/fb_page_id_555/subscribed_apps' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->postJson('/api/integrations/messenger/embedded/exchange', [
            'code' => 'meta_messenger_auth_code',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'connected' => true,
            'connection' => [
                'page_id' => 'fb_page_id_555',
                'page_name' => 'Customer Care Page',
                'connection_mode' => 'embedded',
            ]
        ]);

        $connection = ChannelConnection::where('tenant_id', $this->tenant->id)
            ->where('channel_type', 'messenger')
            ->first();

        $this->assertNotNull($connection);
        $creds = $connection->decrypted_credentials;
        $this->assertEquals('fb_page_id_555', $creds['page_id']);
        $this->assertEquals('page_access_token_666', $creds['page_access_token']);
        $this->assertEquals('page_access_token_666', $creds['access_token']);
        $this->assertEquals('Customer Care Page', $creds['page_name']);
        $this->assertEquals('meta_super_secret_app_key', $creds['app_secret']);
    }

    /**
     * 4. Test BYOK Manual Connect and Outbound Message Sending with phone / recipient sanitation.
     */
    public function test_byok_manual_connect_and_outbound_sending(): void
    {
        $this->actingAs($this->user);

        // Connect WhatsApp BYOK
        $waPayload = [
            'name' => 'BYOK WhatsApp Line',
            'phone_number_id' => '1092837465',
            'whatsapp_business_account_id' => '2093847561',
            'system_user_access_token' => 'byok_wa_token_secret',
            'webhook_secret' => 'tenant_webhook_secret_123',
        ];
        $waConnectRes = $this->postJson('/api/integrations/whatsapp/connect', $waPayload);
        $waConnectRes->assertStatus(200);
        $waConnectRes->assertJson(['connected' => true]);

        $waConn = ChannelConnection::where('tenant_id', $this->tenant->id)
            ->where('channel_type', 'whatsapp')
            ->first();

        // Connect Instagram BYOK
        $igPayload = [
            'name' => 'BYOK Instagram',
            'page_id' => '3094857261',
            'instagram_business_account_id' => '4095867382',
            'page_access_token' => 'byok_ig_page_token',
            'app_secret' => 'tenant_ig_secret_456',
        ];
        $igConnectRes = $this->postJson('/api/integrations/instagram/manual/connect', $igPayload);
        $igConnectRes->assertStatus(200);
        $igConnectRes->assertJson(['connected' => true]);

        $igConn = ChannelConnection::where('tenant_id', $this->tenant->id)
            ->where('channel_type', 'instagram')
            ->first();

        // Connect Messenger BYOK
        $fbPayload = [
            'name' => 'BYOK Messenger',
            'page_id' => '5096878493',
            'page_access_token' => 'byok_fb_page_token',
            'app_secret' => 'tenant_fb_secret_789',
        ];
        $fbConnectRes = $this->postJson('/api/integrations/messenger/manual/connect', $fbPayload);
        $fbConnectRes->assertStatus(200);
        $fbConnectRes->assertJson(['connected' => true]);

        $fbConn = ChannelConnection::where('tenant_id', $this->tenant->id)
            ->where('channel_type', 'messenger')
            ->first();

        // Test WhatsApp Outbound Sending with JID cleaning
        $manager = app(ChannelManager::class);
        $waDriver = $manager->driver('whatsapp');

        Http::fake([
            'https://graph.facebook.com/v21.0/1092837465/messages' => function ($request) {
                $payload = $request->data();
                $this->assertEquals('15551234567', $payload['to']); // JID @s.whatsapp.net and :12 stripped!
                $this->assertEquals('whatsapp', $payload['messaging_product']);
                return Http::response([
                    'messages' => [['id' => 'wamid.HBgLMTU1NTEyMzQ1NjcVAgIGGAIA']]
                ], 200);
            },
            'https://graph.facebook.com/*/me/messages' => function ($request) {
                return Http::response(['message_id' => 'mid.outbound_123'], 200);
            }
        ]);

        $waSendRes = $waDriver->sendMessage($waConn->decrypted_credentials, [
            'external_chat_id' => '+1 (555) 123-4567:12@s.whatsapp.net',
            'body' => 'Hello WhatsApp BYOK!',
        ]);

        $this->assertEquals('sent', $waSendRes['delivery_status']);
        $this->assertEquals('wamid.HBgLMTU1NTEyMzQ1NjcVAgIGGAIA', $waSendRes['external_message_id']);

        // Test Instagram Outbound Sending with ig_ prefix strip
        $igDriver = $manager->driver('instagram');
        $igSendRes = $igDriver->sendMessage($igConn->decrypted_credentials, [
            'external_chat_id' => 'ig_9876543210',
            'body' => 'Hello Instagram BYOK!',
        ]);

        $this->assertEquals('sent', $igSendRes['delivery_status']);
        $this->assertEquals('mid.outbound_123', $igSendRes['external_message_id']);

        // Test Messenger Outbound Sending with fb_ prefix strip
        $fbDriver = $manager->driver('messenger');
        $fbSendRes = $fbDriver->sendMessage($fbConn->decrypted_credentials, [
            'external_chat_id' => 'fb_1122334455',
            'body' => 'Hello Messenger BYOK!',
        ]);

        $this->assertEquals('sent', $fbSendRes['delivery_status']);
        $this->assertEquals('mid.outbound_123', $fbSendRes['external_message_id']);
    }

    /**
     * 5. Test Webhook Inbound Message Ingress and Event Extraction for all Meta Channels.
     */
    public function test_webhook_inbound_ingress_and_event_extraction(): void
    {
        // 1. WhatsApp Connection
        $waConn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WA Inbound Line',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '1092837465',
                'whatsapp_business_account_id' => '2093847561',
                'system_user_access_token' => 'wa_token',
                'webhook_verify_token' => 'wa_verify_123',
                'webhook_secret' => 'wa_secret_456',
            ]
        ]);

        // 2. Instagram Connection
        $igConn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'IG Inbound Line',
            'status' => 'connected',
            'credentials' => [
                'page_id' => '3094857261',
                'instagram_business_account_id' => '4095867382',
                'page_access_token' => 'ig_token',
                'webhook_verify_token' => 'ig_verify_123',
                'app_secret' => 'ig_secret_456',
            ]
        ]);

        // 3. Messenger Connection
        $fbConn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'FB Inbound Line',
            'status' => 'connected',
            'credentials' => [
                'page_id' => '5096878493',
                'page_access_token' => 'fb_token',
                'webhook_verify_token' => 'fb_verify_123',
                'app_secret' => 'fb_secret_456',
            ]
        ]);

        // Verify GET challenge verification on tenant webhook URL
        $waChallengeRes = $this->get("/api/webhooks/channel/{$waConn->id}?hub_mode=subscribe&hub_verify_token=wa_verify_123&hub_challenge=wa_challenge_ok");
        $waChallengeRes->assertStatus(200);
        $this->assertEquals('wa_challenge_ok', $waChallengeRes->getContent());

        // Verify GET challenge on Global Meta webhook route
        $globalChallengeRes = $this->get("/api/webhooks/meta?hub_mode=subscribe&hub_verify_token=meta_test_verify_token&hub_challenge=global_meta_challenge_ok");
        $globalChallengeRes->assertStatus(200);
        $this->assertEquals('global_meta_challenge_ok', $globalChallengeRes->getContent());

        // Test WhatsApp Inbound Message Job processing
        $waWebhookPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '2093847561',
                    'changes' => [
                        [
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15550100',
                                    'phone_number_id' => '1092837465',
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Alice Customer'],
                                        'wa_id' => '15550199999',
                                    ]
                                ],
                                'messages' => [
                                    [
                                        'from' => '15550199999',
                                        'id' => 'wamid.HBgLMTU1NTAxOTk5OTkVAgASGBQz',
                                        'timestamp' => '1712345678',
                                        'text' => ['body' => 'Need pricing info please!'],
                                        'type' => 'text',
                                    ]
                                ]
                            ],
                            'field' => 'messages',
                        ]
                    ]
                ]
            ]
        ];

        $job = new ProcessInboundMessageJob($waConn->id, $waWebhookPayload);
        $job->handle(app(ChannelManager::class));

        $conversation = Conversation::where('channel_connection_id', $waConn->id)
            ->where('external_chat_id', '15550199999')
            ->first();

        $this->assertNotNull($conversation);
        $message = Message::where('conversation_id', $conversation->id)->first();
        $this->assertNotNull($message);
        $this->assertEquals('Need pricing info please!', $message->body);
        $this->assertEquals('inbound', $message->direction);

        // Test Instagram Batched Inbound Messages & Delivery Receipts via extractEvents
        $igDriver = app(ChannelManager::class)->driver('instagram');
        $igBatchedPayload = [
            'object' => 'instagram',
            'entry' => [
                [
                    'id' => '4095867382',
                    'time' => 1712345678,
                    'messaging' => [
                        [
                            'sender' => ['id' => 'ig_customer_777'],
                            'recipient' => ['id' => '4095867382'],
                            'timestamp' => 1712345678,
                            'message' => [
                                'mid' => 'mid.ig_inbound_msg_001',
                                'text' => 'Hi from Instagram DM!',
                            ]
                        ],
                        [
                            'sender' => ['id' => 'ig_customer_777'],
                            'recipient' => ['id' => '4095867382'],
                            'delivery' => [
                                'mids' => ['mid.ig_inbound_msg_001'],
                                'watermark' => 1712345679,
                            ]
                        ]
                    ]
                ]
            ]
        ];

        $igEvents = $igDriver->extractEvents($igBatchedPayload);
        $this->assertCount(2, $igEvents);
        $this->assertEquals('message', $igEvents[0]['type']);
        $this->assertEquals('status', $igEvents[1]['type']);

        $igInboundNormalized = $igDriver->normalizeInboundPayload($igEvents[0]['data']);
        $this->assertEquals('ig_customer_777', $igInboundNormalized['external_chat_id']);
        $this->assertEquals('Hi from Instagram DM!', $igInboundNormalized['body']);

        $igStatusNormalized = $igDriver->normalizeStatusPayload($igEvents[1]['data']);
        $this->assertEquals('mid.ig_inbound_msg_001', $igStatusNormalized['external_message_id']);
        $this->assertEquals('delivered', $igStatusNormalized['delivery_status']);

        // Test Messenger Inbound Messages & Read Receipts via extractEvents
        $fbDriver = app(ChannelManager::class)->driver('messenger');
        $fbBatchedPayload = [
            'object' => 'page',
            'entry' => [
                [
                    'id' => '5096878493',
                    'time' => 1712345678,
                    'messaging' => [
                        [
                            'sender' => ['id' => 'fb_user_888'],
                            'recipient' => ['id' => '5096878493'],
                            'timestamp' => 1712345678,
                            'message' => [
                                'mid' => 'mid.fb_inbound_msg_002',
                                'text' => 'Hello from Facebook Messenger!',
                            ]
                        ],
                        [
                            'sender' => ['id' => 'fb_user_888'],
                            'recipient' => ['id' => '5096878493'],
                            'read' => [
                                'mid' => 'mid.fb_inbound_msg_002',
                                'watermark' => 1712345680,
                            ]
                        ]
                    ]
                ]
            ]
        ];

        $fbEvents = $fbDriver->extractEvents($fbBatchedPayload);
        $this->assertCount(2, $fbEvents);
        $this->assertEquals('message', $fbEvents[0]['type']);
        $this->assertEquals('status', $fbEvents[1]['type']);

        $fbInboundNormalized = $fbDriver->normalizeInboundPayload($fbEvents[0]['data']);
        $this->assertEquals('fb_user_888', $fbInboundNormalized['external_chat_id']);
        $this->assertEquals('Hello from Facebook Messenger!', $fbInboundNormalized['body']);

        $fbStatusNormalized = $fbDriver->normalizeStatusPayload($fbEvents[1]['data']);
        $this->assertEquals('mid.fb_inbound_msg_002', $fbStatusNormalized['external_message_id']);
        $this->assertEquals('read', $fbStatusNormalized['delivery_status']);
    }

    /**
     * 6. Test Social Post Content Publishing on Facebook Page and Instagram Account.
     */
    public function test_social_post_publishing_on_meta_channels(): void
    {
        // 1. Create Facebook Page channel connection
        $fbChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'Main Facebook Page',
            'status' => 'connected',
            'credentials' => [
                'page_id' => '1029384756',
                'page_access_token' => 'fb_page_token_live',
            ]
        ]);

        // 2. Create Instagram Business channel connection
        $igChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Main Instagram Profile',
            'status' => 'connected',
            'credentials' => [
                'instagram_business_account_id' => '178414009281726',
                'page_access_token' => 'ig_page_token_live',
            ]
        ]);

        // 3. Create Social Post targeting both
        $post = SocialPost::create([
            'tenant_id' => $this->tenant->id,
            'author_id' => $this->user->id,
            'title' => 'Big Product Launch',
            'content' => 'We are thrilled to announce our new Omni platform! #launch #meta',
            'media_urls' => ['https://images.unsplash.com/photo-1579202673506-ca3ce28943ef?w=800'],
            'post_type' => 'post',
            'status' => 'draft',
            'timing_type' => 'immediate',
        ]);

        $fbPostChannel = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $fbChannel->id,
            'platform' => 'facebook',
            'status' => 'pending',
        ]);

        $igPostChannel = SocialPostChannel::create([
            'social_post_id' => $post->id,
            'channel_connection_id' => $igChannel->id,
            'platform' => 'instagram',
            'status' => 'pending',
        ]);

        // Mock Meta Graph API responses
        Http::fake([
            // Facebook Photo Post
            'https://graph.facebook.com/v21.0/1029384756/photos' => Http::response([
                'id' => 'fb_published_post_id_9999',
                'post_id' => '1029384756_9999',
            ], 200),

            // Instagram 2-step Containerized Publishing
            'https://graph.facebook.com/v21.0/178414009281726/media' => Http::response([
                'id' => 'ig_container_id_8888',
            ], 200),

            'https://graph.facebook.com/v21.0/ig_container_id_8888*' => Http::response([
                'status_code' => 'FINISHED',
            ], 200),

            'https://graph.facebook.com/v21.0/178414009281726/media_publish' => Http::response([
                'id' => 'ig_live_media_id_7777',
            ], 200),

            'https://graph.facebook.com/v21.0/ig_live_media_id_7777*' => Http::response([
                'permalink' => 'https://www.instagram.com/p/Cxyz12345/',
            ], 200),
        ]);

        $service = app(SocialPostPublishingService::class);
        $service->publishPost($post);

        $fbPostChannel->refresh();
        $this->assertEquals('published', $fbPostChannel->status);
        $this->assertEquals('fb_published_post_id_9999', $fbPostChannel->external_post_id);
        $this->assertStringContainsString('https://www.facebook.com/1029384756/posts/', $fbPostChannel->permalink);

        $igPostChannel->refresh();
        $this->assertEquals('published', $igPostChannel->status);
        $this->assertEquals('ig_live_media_id_7777', $igPostChannel->external_post_id);
        $this->assertEquals('https://www.instagram.com/p/Cxyz12345/', $igPostChannel->permalink);

        $post->refresh();
        $this->assertEquals('published', $post->status);
    }
}
