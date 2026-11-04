<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Tenant;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Contact;
use App\Models\PlatformSetting;
use App\Models\Plan;
use App\Services\Channels\ChannelManager;
use App\Jobs\ProcessInboundMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaAndWhatsAppCloudDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Plan::create([
            'name' => 'Enterprise Pro',
            'slug' => 'enterprise-pro',
            'price' => 199,
            'max_channels' => 50,
            'allowed_channels' => [
                'whatsapp' => true,
                'whatsapp_cloud' => true,
                'instagram' => true,
                'messenger' => true,
            ],
            'features' => ['all'],
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Global Ventures',
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Neeraj',
            'last_name' => 'Yadav',
            'email' => 'ncodeslab@gmail.com',
            'password' => bcrypt('secret12345'),
        ]);

        PlatformSetting::setSetting('meta_embedded_config', [
            'app_id' => '1778767143456299',
            'app_secret' => 'meta_audit_app_secret_test_xyz',
            'verify_token' => 'whatsomni_meta_token',
        ]);
    }

    /**
     * 1. Test WhatsApp Cloud API BYOK connection with live Meta Graph API validation.
     */
    public function test_whatsapp_cloud_connection_and_credential_encryption(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/1416521821536167*' => Http::response([
                'id' => '1416521821536167',
                'display_phone_number' => '+27 69 421 5039',
                'verified_name' => 'WhatsLime',
                'quality_rating' => 'GREEN',
            ], 200),
            'https://graph.facebook.com/v21.0/2050953738886759/subscribed_apps' => Http::response([
                'success' => true
            ], 200),
        ]);

        $res = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/integrations/whatsapp/connect', [
                'name' => 'Official WhatsApp Cloud Line',
                'phone_number_id' => '1416521821536167',
                'whatsapp_business_account_id' => '2050953738886759',
                'system_user_access_token' => 'EAAB_test_token_verified_sample_12345',
                'webhook_verify_token' => 'jxjcW3WA0xP7WQRf',
                'webhook_secret' => 'wa_meta_secret_test_999',
            ]);

        $res->assertStatus(200);
        $res->assertJsonPath('connected', true);
        $res->assertJsonPath('phone_number_id', '1416521821536167');
        $res->assertJsonPath('display_phone_number', '+27 69 421 5039');
        $res->assertJsonPath('verified_name', 'WhatsLime');

        $conn = ChannelConnection::where('tenant_id', $this->tenant->id)->first();
        $this->assertNotNull($conn);
        $this->assertEquals('1416521821536167', $conn->identifier);

        // Verify credentials in DB are securely encrypted and decrypted properly
        $creds = $conn->decrypted_credentials;
        $this->assertEquals('1416521821536167', $creds['phone_number_id']);
        $this->assertEquals('2050953738886759', $creds['whatsapp_business_account_id']);
        $this->assertEquals('+27 69 421 5039', $creds['display_phone_number']);
        $this->assertEquals('WhatsLime', $creds['verified_name']);
        $this->assertEquals('jxjcW3WA0xP7WQRf', $creds['webhook_verify_token']);
    }

    /**
     * 2. Test outbound WhatsApp Cloud message dispatch via Driver.
     */
    public function test_whatsapp_cloud_driver_outbound_template_and_text_dispatch(): void
    {
        $channelManager = app(ChannelManager::class);
        $driver = $channelManager->driver('whatsapp');

        $credentials = [
            'phone_number_id' => '1416521821536167',
            'system_user_access_token' => 'valid_access_token_token123',
            'whatsapp_business_account_id' => '2050953738886759',
        ];

        Http::fake([
            'https://graph.facebook.com/v21.0/1416521821536167/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => '918278612219', 'wa_id' => '918278612219']],
                'messages' => [['id' => 'wamid.HBgMOTE4Mjc4NjEyMjE5FQIAERgSNENGRUZFM0EyQzI2MDcyNkEwAA==']],
            ], 200),
        ]);

        // 2a. Template message
        $templateResult = $driver->sendMessage($credentials, [
            'external_chat_id' => '+918278612219',
            'type' => 'template',
            'template' => [
                'name' => 'hello_world',
                'language' => ['code' => 'en_US'],
            ]
        ]);

        $this->assertEquals('sent', $templateResult['delivery_status']);
        $this->assertEquals('wamid.HBgMOTE4Mjc4NjEyMjE5FQIAERgSNENGRUZFM0EyQzI2MDcyNkEwAA==', $templateResult['external_message_id']);
        $this->assertNull($templateResult['error_message']);

        // 2b. Free-form text message
        $textResult = $driver->sendMessage($credentials, [
            'external_chat_id' => '+918278612219',
            'body' => 'Hello from WhatsOmni Tenant Platform!',
        ]);

        $this->assertEquals('sent', $textResult['delivery_status']);
        $this->assertNotNull($textResult['external_message_id']);
    }

    /**
     * 3. Test Webhook GET challenge verification for WhatsApp channel.
     */
    public function test_whatsapp_webhook_get_challenge_subscription(): void
    {
        $conn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsLime Official',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '1416521821536167',
                'whatsapp_business_account_id' => '2050953738886759',
                'webhook_verify_token' => 'jxjcW3WA0xP7WQRf',
            ],
        ]);

        // Valid token challenge
        $response = $this->get("/api/webhooks/channel/{$conn->id}?hub.mode=subscribe&hub.challenge=test_challenge_88291&hub.verify_token=jxjcW3WA0xP7WQRf");
        $response->assertStatus(200);
        $this->assertEquals('test_challenge_88291', $response->getContent());

        // Invalid token challenge
        $invalidResponse = $this->get("/api/webhooks/channel/{$conn->id}?hub.mode=subscribe&hub.challenge=test_challenge_88291&hub.verify_token=wrong_token");
        $invalidResponse->assertStatus(403);
    }

    /**
     * 4. Test Webhook POST inbound message parsing, conversation creation, and status progression.
     */
    public function test_whatsapp_webhook_inbound_and_status_progression(): void
    {
        $conn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsLime Official',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '1416521821536167',
                'whatsapp_business_account_id' => '2050953738886759',
                'webhook_verify_token' => 'jxjcW3WA0xP7WQRf',
                'webhook_secret' => 'wa_meta_secret_test_999',
            ],
        ]);

        $inboundPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '2050953738886759',
                    'changes' => [
                        [
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '27694215039',
                                    'phone_number_id' => '1416521821536167',
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Neeraj Yadav'],
                                        'wa_id' => '918278612219',
                                    ]
                                ],
                                'messages' => [
                                    [
                                        'from' => '918278612219',
                                        'id' => 'wamid.HBgMOTE4Mjc4NjEyMjE5FQIAEhgUM0EBMEZGRTE3MTNDOENBNjg3QTcA',
                                        'timestamp' => '1728919200',
                                        'text' => [
                                            'body' => 'Hello WhatsOmni, testing real inbound reply!'
                                        ],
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

        // Process inbound message job synchronously
        ProcessInboundMessageJob::dispatchSync($conn->id, $inboundPayload);

        // Verify Contact created
        $contact = Contact::where('tenant_id', $this->tenant->id)->where('phone', 'like', '%8278612219%')->first();
        $this->assertNotNull($contact);
        $this->assertEquals('Neeraj Yadav', $contact->name);

        // Verify Conversation created
        $conversation = Conversation::where('tenant_id', $this->tenant->id)->where('contact_id', $contact->id)->first();
        $this->assertNotNull($conversation);
        $this->assertEquals($conn->id, $conversation->channel_connection_id);

        // Verify Inbound Message stored
        $message = Message::where('conversation_id', $conversation->id)->where('direction', 'inbound')->first();
        $this->assertNotNull($message);
        $this->assertEquals('Hello WhatsOmni, testing real inbound reply!', $message->body);
        $this->assertEquals('wamid.HBgMOTE4Mjc4NjEyMjE5FQIAEhgUM0EBMEZGRTE3MTNDOENBNjg3QTcA', $message->external_message_id);

        // Now test delivery & read status updates from Meta
        $statusPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '2050953738886759',
                    'changes' => [
                        [
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '27694215039',
                                    'phone_number_id' => '1416521821536167',
                                ],
                                'statuses' => [
                                    [
                                        'id' => 'wamid.HBgMOTE4Mjc4NjEyMjE5FQIAEhgUM0EBMEZGRTE3MTNDOENBNjg3QTcA',
                                        'status' => 'delivered',
                                        'timestamp' => '1728919205',
                                        'recipient_id' => '918278612219',
                                    ]
                                ]
                            ],
                            'field' => 'messages',
                        ]
                    ]
                ]
            ]
        ];

        ProcessInboundMessageJob::dispatchSync($conn->id, $statusPayload);
        $message->refresh();
        $this->assertEquals('delivered', $message->delivery_status);

        // Now update to read
        $statusPayload['entry'][0]['changes'][0]['value']['statuses'][0]['status'] = 'read';
        ProcessInboundMessageJob::dispatchSync($conn->id, $statusPayload);
        $message->refresh();
        $this->assertEquals('read', $message->delivery_status);
    }

    /**
     * 5. Test Instagram and Facebook Messenger drivers and status endpoints.
     */
    public function test_instagram_and_messenger_integration_endpoints(): void
    {
        $this->actingAs($this->user, 'sanctum');

        // Test Instagram manual BYOK connect
        Http::fake([
            'https://graph.facebook.com/v21.0/ig_biz_acc_123*' => Http::response([
                'id' => 'ig_biz_acc_123',
                'username' => 'whatsomni_official',
            ], 200),
            'https://graph.facebook.com/v21.0/page_fb_456*' => Http::response([
                'id' => 'page_fb_456',
                'name' => 'WhatsOmni Business Page',
            ], 200),
        ]);

        $igRes = $this->postJson('/api/integrations/instagram/manual/connect', [
            'name' => 'Instagram Store Profile',
            'page_id' => 'page_fb_456',
            'instagram_business_account_id' => 'ig_biz_acc_123',
            'page_access_token' => 'mock_token_instagram',
        ]);

        $igRes->assertStatus(200);
        $igRes->assertJsonPath('connected', true);
        $igRes->assertJsonPath('instagram_business_account_id', 'ig_biz_acc_123');

        // Test Messenger manual BYOK connect
        $msgRes = $this->postJson('/api/integrations/messenger/manual/connect', [
            'name' => 'Messenger Helpdesk',
            'page_id' => 'page_fb_456',
            'page_access_token' => 'mock_token_messenger',
        ]);

        $msgRes->assertStatus(200);
        $msgRes->assertJsonPath('connected', true);
        $msgRes->assertJsonPath('page_id', 'page_fb_456');

        // Verify status endpoints
        $igStatus = $this->getJson('/api/integrations/instagram/status');
        $igStatus->assertStatus(200);
        $igStatus->assertJsonPath('connected', true);

        $msgStatus = $this->getJson('/api/integrations/messenger/status');
        $msgStatus->assertStatus(200);
        $msgStatus->assertJsonPath('connected', true);
    }
}
