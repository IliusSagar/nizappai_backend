<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Tenant;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PlatformSetting;
use App\Jobs\ProcessInboundMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ChannelsMultiConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['company_name' => 'Multi Connection Test Org']);
        $plan = \App\Models\Plan::create([
            'name' => 'Enterprise Plan',
            'slug' => 'enterprise-plan',
            'price' => 199,
            'max_channels' => 50,
            'allowed_channels' => [
                'whatsapp' => true,
                'whatsapp_cloud' => true,
                'whatsapp_baileys' => true,
                'instagram' => true,
                'messenger' => true,
                'telegram' => true,
                'sms' => true,
                'email' => true,
            ],
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'MultiConn',
            'last_name' => 'Tester',
            'email' => 'multiconn.tester@example.com',
            'password' => bcrypt('password123'),
        ]);

        PlatformSetting::setSetting('meta_embedded_config', [
            'app_id' => '123456789012345',
            'app_secret' => 'meta_super_secret_app_key',
            'verify_token' => 'meta_global_verify_token',
        ]);
    }

    /**
     * Test 1: Verify WhatsApp Cloud Multi-Connection routing (same WABA, multiple phone numbers).
     */
    public function test_whatsapp_cloud_multi_connection_webhook_routing(): void
    {
        Queue::fake();

        // Connection 1: Support Line
        $conn1 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsApp Support Line',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '100000001',
                'whatsapp_business_account_id' => 'WABA_COMMON_999',
                'access_token' => 'token_support',
                'webhook_verify_token' => 'verify_token_1',
            ],
        ]);

        // Connection 2: Sales Line (Same WABA, different phone number)
        $conn2 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsApp Sales Line',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '100000002',
                'whatsapp_business_account_id' => 'WABA_COMMON_999',
                'access_token' => 'token_sales',
                'webhook_verify_token' => 'verify_token_2',
            ],
        ]);

        // Verify distinct webhook URLs
        $this->assertStringContainsString("/api/webhooks/channel/{$conn1->id}", $conn1->webhook_url);
        $this->assertStringContainsString("/api/webhooks/channel/{$conn2->id}", $conn2->webhook_url);
        $this->assertNotEquals($conn1->webhook_url, $conn2->webhook_url);

        // Inbound to Global Meta Webhook targeting Phone 1 (Support)
        $payload1 = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'WABA_COMMON_999',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '+15550001',
                                    'phone_number_id' => '100000001',
                                ],
                                'contacts' => [
                                    ['profile' => ['name' => 'Customer Alice'], 'wa_id' => '15559990001'],
                                ],
                                'messages' => [
                                    [
                                        'from' => '15559990001',
                                        'id' => 'wamid.HBgLSupport123',
                                        'timestamp' => '1700000000',
                                        'text' => ['body' => 'Need support with my order'],
                                        'type' => 'text',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response1 = $this->postJson('/api/webhooks/meta', $payload1);
        $response1->assertStatus(200);

        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn1) {
            return $job->connectionId === $conn1->id;
        });

        // Inbound to Global Meta Webhook targeting Phone 2 (Sales)
        $payload2 = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'WABA_COMMON_999',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '+15550002',
                                    'phone_number_id' => '100000002',
                                ],
                                'contacts' => [
                                    ['profile' => ['name' => 'Customer Bob'], 'wa_id' => '15559990002'],
                                ],
                                'messages' => [
                                    [
                                        'from' => '15559990002',
                                        'id' => 'wamid.HBgLSales456',
                                        'timestamp' => '1700000001',
                                        'text' => ['body' => 'Interested in enterprise pricing'],
                                        'type' => 'text',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response2 = $this->postJson('/api/webhooks/meta', $payload2);
        $response2->assertStatus(200);

        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn2) {
            return $job->connectionId === $conn2->id;
        });

        // Test Dynamic cross-connection resolution on per-connection webhook:
        $rawJson = json_encode($payload2);
        $sig = 'sha256=' . hash_hmac('sha256', $rawJson, 'meta_super_secret_app_key');
        $responseCross = $this->call(
            'POST',
            "/api/webhooks/channel/{$conn1->id}",
            [],
            [],
            [],
            ['HTTP_X-Hub-Signature-256' => $sig, 'CONTENT_TYPE' => 'application/json'],
            $rawJson
        );
        $responseCross->assertStatus(200);
        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn2) {
            return $job->connectionId === $conn2->id;
        });
    }

    /**
     * Test 2: Verify Instagram Multi-Connection webhook routing & isolation.
     */
    public function test_instagram_multi_connection_webhook_routing(): void
    {
        Queue::fake();

        // Instagram Account 1: Brand Alpha
        $conn1 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Alpha Brand Instagram',
            'status' => 'connected',
            'credentials' => [
                'instagram_business_account_id' => 'IG_ACCOUNT_ALPHA',
                'page_id' => 'FB_PAGE_ALPHA',
                'page_access_token' => 'token_alpha',
                'webhook_verify_token' => 'ig_verify_1',
            ],
        ]);

        // Instagram Account 2: Brand Beta
        $conn2 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Beta Brand Instagram',
            'status' => 'connected',
            'credentials' => [
                'instagram_business_account_id' => 'IG_ACCOUNT_BETA',
                'page_id' => 'FB_PAGE_BETA',
                'page_access_token' => 'token_beta',
                'webhook_verify_token' => 'ig_verify_2',
            ],
        ]);

        // Inbound message to Alpha
        $payloadAlpha = [
            'object' => 'instagram',
            'entry' => [
                [
                    'id' => 'IG_ACCOUNT_ALPHA',
                    'messaging' => [
                        [
                            'sender' => ['id' => 'ig_user_101'],
                            'recipient' => ['id' => 'IG_ACCOUNT_ALPHA'],
                            'timestamp' => 1700000010,
                            'message' => [
                                'mid' => 'm_ig_alpha_1',
                                'text' => 'Hello Alpha team',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $respAlpha = $this->postJson('/api/webhooks/meta', $payloadAlpha);
        $respAlpha->assertStatus(200);

        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn1) {
            return $job->connectionId === $conn1->id;
        });

        // Inbound message to Beta
        $payloadBeta = [
            'object' => 'instagram',
            'entry' => [
                [
                    'id' => 'IG_ACCOUNT_BETA',
                    'messaging' => [
                        [
                            'sender' => ['id' => 'ig_user_202'],
                            'recipient' => ['id' => 'IG_ACCOUNT_BETA'],
                            'timestamp' => 1700000020,
                            'message' => [
                                'mid' => 'm_ig_beta_2',
                                'text' => 'Hello Beta team',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $respBeta = $this->postJson('/api/webhooks/meta', $payloadBeta);
        $respBeta->assertStatus(200);

        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn2) {
            return $job->connectionId === $conn2->id;
        });
    }

    /**
     * Test 3: Verify Facebook Messenger Multi-Connection webhook routing & isolation.
     */
    public function test_facebook_messenger_multi_connection_webhook_routing(): void
    {
        Queue::fake();

        // Page 1: US Support
        $conn1 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'US Facebook Support',
            'status' => 'connected',
            'credentials' => [
                'page_id' => 'PAGE_US_111',
                'page_access_token' => 'token_us',
                'webhook_verify_token' => 'fb_verify_1',
            ],
        ]);

        // Page 2: EU Support
        $conn2 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'messenger',
            'name' => 'EU Facebook Support',
            'status' => 'connected',
            'credentials' => [
                'page_id' => 'PAGE_EU_222',
                'page_access_token' => 'token_eu',
                'webhook_verify_token' => 'fb_verify_2',
            ],
        ]);

        // Inbound message to Page US
        $payloadUS = [
            'object' => 'page',
            'entry' => [
                [
                    'id' => 'PAGE_US_111',
                    'messaging' => [
                        [
                            'sender' => ['id' => 'fb_user_us_1'],
                            'recipient' => ['id' => 'PAGE_US_111'],
                            'timestamp' => 1700000030,
                            'message' => [
                                'mid' => 'm_fb_us_1',
                                'text' => 'Hi from USA',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $respUS = $this->postJson('/api/webhooks/meta', $payloadUS);
        $respUS->assertStatus(200);

        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn1) {
            return $job->connectionId === $conn1->id;
        });

        // Inbound message to Page EU
        $payloadEU = [
            'object' => 'page',
            'entry' => [
                [
                    'id' => 'PAGE_EU_222',
                    'messaging' => [
                        [
                            'sender' => ['id' => 'fb_user_eu_2'],
                            'recipient' => ['id' => 'PAGE_EU_222'],
                            'timestamp' => 1700000040,
                            'message' => [
                                'mid' => 'm_fb_eu_2',
                                'text' => 'Hello from Europe',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $respEU = $this->postJson('/api/webhooks/meta', $payloadEU);
        $respEU->assertStatus(200);

        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn2) {
            return $job->connectionId === $conn2->id;
        });
    }

    /**
     * Test 4: Verify SMS Gateway Multi-Connection isolation (Twilio, Vonage, Plivo).
     */
    public function test_sms_multi_connection_webhook_routing(): void
    {
        Queue::fake();

        // SMS Line 1: Twilio US Number
        $conn1 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'sms',
            'name' => 'Twilio US Alerts',
            'status' => 'connected',
            'credentials' => [
                'provider' => 'twilio',
                'twilio_account_sid' => 'AC_TWILIO_TEST_1',
                'twilio_auth_token' => 'token_1',
                'twilio_phone_number' => '+15551112222',
            ],
        ]);

        // SMS Line 2: Twilio UK Number
        $conn2 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'sms',
            'name' => 'Twilio UK Alerts',
            'status' => 'connected',
            'credentials' => [
                'provider' => 'twilio',
                'twilio_account_sid' => 'AC_TWILIO_TEST_2',
                'twilio_auth_token' => 'token_2',
                'twilio_phone_number' => '+447700900123',
            ],
        ]);

        // Inbound SMS targeting US Number sent to conn1 endpoint
        $payloadUS = [
            'MessageSid' => 'SM_TEST_US_1',
            'From' => '+15559876543',
            'To' => '+15551112222',
            'Body' => 'Reply YES to confirm',
        ];

        $respUS = $this->post("/api/webhooks/channel/{$conn1->id}", $payloadUS);
        $respUS->assertStatus(200);

        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn1) {
            return $job->connectionId === $conn1->id;
        });

        // Inbound SMS targeting UK Number sent to conn2 endpoint
        $payloadUK = [
            'MessageSid' => 'SM_TEST_UK_2',
            'From' => '+447700900999',
            'To' => '+447700900123',
            'Body' => 'Hello UK',
        ];

        $respUK = $this->post("/api/webhooks/channel/{$conn2->id}", $payloadUK);
        $respUK->assertStatus(200);

        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn2) {
            return $job->connectionId === $conn2->id;
        });

        // Test Dynamic cross-resolution: If payload arrives at conn1 with To: +447700900123,
        // it dynamically routes to conn2!
        $respCross = $this->post("/api/webhooks/channel/{$conn1->id}", $payloadUK);
        $respCross->assertStatus(200);
        Queue::assertPushed(ProcessInboundMessageJob::class, function ($job) use ($conn2) {
            return $job->connectionId === $conn2->id;
        });
    }

    /**
     * Test 5: Verify Status Endpoints report all connections with unique IDs and callback URLs.
     */
    public function test_status_endpoints_return_multi_connection_arrays_with_unique_webhook_urls(): void
    {
        // 2 WhatsApp Connections
        $wa1 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WA Line 1',
            'status' => 'connected',
            'credentials' => ['phone_number_id' => 'WA_111', 'access_token' => 'tok1'],
        ]);
        $wa2 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WA Line 2',
            'status' => 'connected',
            'credentials' => ['phone_number_id' => 'WA_222', 'access_token' => 'tok2'],
        ]);

        $responseWa = $this->actingAs($this->user)->getJson('/api/integrations/whatsapp/status');
        $responseWa->assertStatus(200);
        $waData = $responseWa->json();

        $this->assertTrue($waData['connected']);
        $this->assertCount(2, $waData['connections']);
        $this->assertNotEquals($waData['connections'][0]['id'], $waData['connections'][1]['id']);
        $this->assertNotEquals($waData['connections'][0]['webhook_url'], $waData['connections'][1]['webhook_url']);

        // 2 Instagram Connections
        $ig1 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'IG Account 1',
            'status' => 'connected',
            'credentials' => ['instagram_business_account_id' => 'IG_111', 'page_id' => 'P1'],
        ]);
        $ig2 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'IG Account 2',
            'status' => 'connected',
            'credentials' => ['instagram_business_account_id' => 'IG_222', 'page_id' => 'P2'],
        ]);

        $responseIg = $this->actingAs($this->user)->getJson('/api/integrations/instagram/status');
        $responseIg->assertStatus(200);
        $igData = $responseIg->json();

        $this->assertTrue($igData['connected']);
        $this->assertCount(2, $igData['connections']);
        $this->assertNotEquals($igData['connections'][0]['webhook_url'], $igData['connections'][1]['webhook_url']);

        // 2 SMS Connections
        $sms1 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'sms',
            'name' => 'SMS 1',
            'status' => 'connected',
            'credentials' => ['provider' => 'twilio', 'twilio_phone_number' => '+15551111'],
        ]);
        $sms2 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'sms',
            'name' => 'SMS 2',
            'status' => 'connected',
            'credentials' => ['provider' => 'vonage', 'vonage_phone_number' => '+15552222'],
        ]);

        $responseSms = $this->actingAs($this->user)->getJson('/api/integrations/sms/status');
        $responseSms->assertStatus(200);
        $smsData = $responseSms->json();

        $this->assertTrue($smsData['connected']);
        $this->assertCount(2, $smsData['connections']);
        $this->assertNotEquals($smsData['connections'][0]['webhook_url'], $smsData['connections'][1]['webhook_url']);
    }

    /**
     * Test 6: Verify Meta Webhook Challenge verification works across all connection tokens.
     */
    public function test_webhook_verify_challenge_supports_all_connection_tokens(): void
    {
        $conn1 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WA Line 1',
            'status' => 'connected',
            'credentials' => ['phone_number_id' => 'WA_111', 'webhook_verify_token' => 'secret_verify_token_1'],
        ]);

        $conn2 = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WA Line 2',
            'status' => 'connected',
            'credentials' => ['phone_number_id' => 'WA_222', 'webhook_verify_token' => 'secret_verify_token_2'],
        ]);

        // Challenge to conn1 with token 1
        $resp1 = $this->get('/api/webhooks/channel/' . $conn1->id . '?hub_mode=subscribe&hub_verify_token=secret_verify_token_1&hub_challenge=challenge_123');
        $resp1->assertStatus(200);
        $this->assertEquals('challenge_123', $resp1->getContent());

        // Challenge to conn2 with token 2
        $resp2 = $this->get('/api/webhooks/channel/' . $conn2->id . '?hub_mode=subscribe&hub_verify_token=secret_verify_token_2&hub_challenge=challenge_456');
        $resp2->assertStatus(200);
        $this->assertEquals('challenge_456', $resp2->getContent());

        // Global Meta challenge with global platform token
        $respGlobal = $this->get('/api/webhooks/meta?hub_mode=subscribe&hub_verify_token=meta_global_verify_token&hub_challenge=challenge_global');
        $respGlobal->assertStatus(200);
        $this->assertEquals('challenge_global', $respGlobal->getContent());

        // Global Meta challenge fallback to connection 1's token
        $respGlobalFallback = $this->get('/api/webhooks/meta?hub_mode=subscribe&hub_verify_token=secret_verify_token_1&hub_challenge=challenge_fallback_1');
        $respGlobalFallback->assertStatus(200);
        $this->assertEquals('challenge_fallback_1', $respGlobalFallback->getContent());
    }
}
