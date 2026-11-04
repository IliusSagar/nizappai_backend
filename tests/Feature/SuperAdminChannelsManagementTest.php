<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\ChannelConnection;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PlanLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminChannelsManagementTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $role;
    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->role = AdminRole::firstOrCreate(
            ['name' => 'Super Admin'],
            ['permissions' => ['*']]
        );

        $this->admin = Admin::firstOrCreate(
            ['email' => 'superadmin_test_' . uniqid() . '@whatsomni.com'],
            [
                'role_id' => $this->role->id,
                'name' => 'Super Administrator',
                'first_name' => 'Super',
                'last_name' => 'Administrator',
                'password' => bcrypt('password123'),
                'status' => 'active',
            ]
        );

        $this->tenant = Tenant::create(['company_name' => 'Test Tenant Lab']);
        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@tenantlab.io',
            'password' => bcrypt('password123'),
        ]);

        // Default channels enabled
        PlatformSetting::setSetting('channels_enabled', [
            'whatsapp_cloud' => true,
            'whatsapp_baileys' => true,
            'instagram' => true,
            'messenger' => true,
            'telegram' => true,
            'sms' => true,
            'email' => true,
            'tiktok' => true,
            'linkedin' => true,
        ]);

        PlatformSetting::setSetting('meta_embedded_config', [
            'app_id' => '998877665544332',
            'app_secret' => 'super_meta_secret_key_123',
            'whatsapp_config_id' => 'wa_cfg_101',
            'instagram_config_id' => 'ig_cfg_202',
            'messenger_config_id' => 'ms_cfg_303',
        ]);
    }

    /**
     * Requirement 1: Test WhatsApp Embedded Signup exchange with long-lived token & upsert on duplicate.
     */
    public function test_whatsapp_embedded_signup_exchanges_long_lived_token_and_upserts(): void
    {
        $plan = Plan::create([
            'name' => 'Scale Plan',
            'slug' => 'scale',
            'max_channels' => 10,
            'allowed_channels' => ['whatsapp_cloud' => 5],
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        Http::fake([
            // 1. Initial short-lived code exchange
            'https://graph.facebook.com/v21.0/oauth/access_token*code=wa_auth_code_123*' => Http::response([
                'access_token' => 'wa_short_lived_token',
                'token_type' => 'bearer',
            ], 200),

            // 2. Long-lived token exchange
            'https://graph.facebook.com/v21.0/oauth/access_token*grant_type=fb_exchange_token*' => Http::response([
                'access_token' => 'wa_long_lived_token_60_days',
                'token_type' => 'bearer',
            ], 200),

            // 3. debug_token discovery
            'https://graph.facebook.com/v21.0/debug_token*' => Http::response([
                'data' => [
                    'granular_scopes' => [
                        ['scope' => 'whatsapp_business_management', 'target_ids' => ['waba_auto_999']],
                    ]
                ]
            ], 200),

            // 4. phone numbers query
            'https://graph.facebook.com/v21.0/waba_auto_999/phone_numbers*' => Http::response([
                'data' => [
                    [
                        'id' => 'phone_num_id_888',
                        'display_phone_number' => '+1 555-0199',
                        'verified_name' => 'WhatsOmni Support',
                    ]
                ]
            ], 200),

            // 5. subscribed_apps
            'https://graph.facebook.com/v21.0/waba_auto_999/subscribed_apps' => Http::response(['success' => true], 200),
        ]);

        // First connection
        $res = $this->actingAs($this->user)->postJson('/api/integrations/whatsapp/embedded/exchange', [
            'code' => 'wa_auth_code_123',
            'name' => 'WhatsApp Primary Support',
        ]);

        $res->assertStatus(200);
        $res->assertJson(['success' => true, 'connected' => true]);

        $this->assertDatabaseHas('channel_connections', [
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsApp Primary Support',
        ]);

        $conn = ChannelConnection::where('tenant_id', $this->tenant->id)->first();
        $this->assertEquals('wa_long_lived_token_60_days', $conn->decrypted_credentials['access_token']);
        $this->assertEquals('phone_num_id_888', $conn->decrypted_credentials['phone_number_id']);

        // Second connection with same phone ID (reconnect) -> should update in-place without creating duplicate
        $res2 = $this->actingAs($this->user)->postJson('/api/integrations/whatsapp/embedded/exchange', [
            'code' => 'wa_auth_code_123',
            'name' => 'WhatsApp Support Renamed',
        ]);
        $res2->assertStatus(200);

        $this->assertEquals(1, ChannelConnection::where('tenant_id', $this->tenant->id)->count());
        $this->assertEquals('WhatsApp Support Renamed', ChannelConnection::where('tenant_id', $this->tenant->id)->first()->name);
    }

    /**
     * Requirement 1 & 2: Test Instagram Embedded Signup exchange and upsert on duplicate.
     */
    public function test_instagram_embedded_signup_exchanges_token_and_upserts(): void
    {
        $plan = Plan::create([
            'name' => 'Scale Plan',
            'slug' => 'scale',
            'max_channels' => 10,
            'allowed_channels' => ['instagram' => 5],
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        Http::fake([
            'https://graph.facebook.com/v21.0/oauth/access_token*code=ig_auth_code_123*' => Http::response([
                'access_token' => 'ig_short_token',
            ], 200),
            'https://graph.facebook.com/v21.0/oauth/access_token*grant_type=fb_exchange_token*' => Http::response([
                'access_token' => 'ig_long_lived_token',
            ], 200),
            'https://graph.facebook.com/v21.0/me/accounts*' => Http::response([
                'data' => [
                    [
                        'id' => 'page_fb_111',
                        'name' => 'WhatsOmni IG Brand Page',
                        'access_token' => 'page_token_ig_111',
                        'instagram_business_account' => [
                            'id' => 'ig_biz_acc_777',
                            'username' => 'whatsomni_official',
                        ]
                    ]
                ]
            ], 200),
            'https://graph.facebook.com/v21.0/page_fb_111/subscribed_apps' => Http::response(['success' => true], 200),
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/integrations/instagram/embedded/exchange', [
            'code' => 'ig_auth_code_123',
            'name' => 'Instagram Brand Channel',
        ]);

        $res->assertStatus(200);
        $res->assertJson(['success' => true, 'connected' => true]);

        $this->assertDatabaseHas('channel_connections', [
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Instagram Brand Channel',
        ]);

        // Reconnect -> should update existing record without duplicating
        $res2 = $this->actingAs($this->user)->postJson('/api/integrations/instagram/embedded/exchange', [
            'code' => 'ig_auth_code_123',
            'name' => 'Instagram Brand Channel Updated',
        ]);
        $res2->assertStatus(200);
        $this->assertEquals(1, ChannelConnection::where('tenant_id', $this->tenant->id)->count());
        $this->assertEquals('Instagram Brand Channel Updated', ChannelConnection::where('tenant_id', $this->tenant->id)->first()->name);
    }

    /**
     * Requirement 1 & 2: Test Messenger Embedded Signup exchange and upsert on duplicate.
     */
    public function test_messenger_embedded_signup_exchanges_token_and_upserts(): void
    {
        $plan = Plan::create([
            'name' => 'Scale Plan',
            'slug' => 'scale',
            'max_channels' => 10,
            'allowed_channels' => ['messenger' => 5],
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        Http::fake([
            'https://graph.facebook.com/v21.0/oauth/access_token*code=ms_auth_code_123*' => Http::response([
                'access_token' => 'ms_short_token',
            ], 200),
            'https://graph.facebook.com/v21.0/oauth/access_token*grant_type=fb_exchange_token*' => Http::response([
                'access_token' => 'ms_long_token',
            ], 200),
            'https://graph.facebook.com/v21.0/me/accounts*' => Http::response([
                'data' => [
                    [
                        'id' => 'page_fb_messenger_999',
                        'name' => 'Customer Care Facebook Page',
                        'access_token' => 'page_messenger_token_999',
                    ]
                ]
            ], 200),
            'https://graph.facebook.com/v21.0/page_fb_messenger_999/subscribed_apps' => Http::response(['success' => true], 200),
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/integrations/messenger/embedded/exchange', [
            'code' => 'ms_auth_code_123',
            'name' => 'Facebook Messenger Support',
        ]);

        $res->assertStatus(200);
        $res->assertJson(['success' => true, 'connected' => true]);

        $this->assertEquals(1, ChannelConnection::where('tenant_id', $this->tenant->id)->count());

        // Reconnect
        $res2 = $this->actingAs($this->user)->postJson('/api/integrations/messenger/embedded/exchange', [
            'code' => 'ms_auth_code_123',
            'name' => 'Facebook Messenger Support Updated',
        ]);
        $res2->assertStatus(200);
        $this->assertEquals(1, ChannelConnection::where('tenant_id', $this->tenant->id)->count());
        $this->assertEquals('Facebook Messenger Support Updated', ChannelConnection::where('tenant_id', $this->tenant->id)->first()->name);
    }

    /**
     * Requirement 2: Super Admin Connection Modes management and secret fallback.
     */
    public function test_superadmin_connection_modes_management_and_secret_fallback(): void
    {
        // 1. Secret fallback to PlatformSetting facebook_client_secret
        PlatformSetting::setSetting('meta_embedded_config', [
            'app_id' => 'meta_app_fb_fallback_id',
            'app_secret' => '',
        ]);
        PlatformSetting::setSetting('facebook_client_secret', 'fallback_fb_app_secret_999');

        $res = $this->actingAs($this->admin, 'admin')->getJson('/api/admin/channels/connection-modes');
        $res->assertStatus(200);
        $res->assertJson([
            'meta_config' => [
                'has_secret' => true,
                'app_id' => 'meta_app_fb_fallback_id',
            ]
        ]);

        // 2. Update connection modes to 'embedded'
        $updateRes = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/channels/connection-modes', [
            'connection_modes' => [
                'whatsapp_cloud' => 'embedded',
                'instagram' => 'manual',
                'messenger' => 'both',
            ]
        ]);
        $updateRes->assertStatus(200);
        $updateRes->assertJson([
            'connection_modes' => [
                'whatsapp_cloud' => 'embedded',
                'instagram' => 'manual',
                'messenger' => 'both',
            ]
        ]);
    }

    /**
     * Requirement 3 & 4: TikTok channel OAuth authorization URL, token callback & app configuration.
     */
    public function test_tiktok_configuration_oauth_scopes_and_callback(): void
    {
        // 1. Super Admin configures TikTok developer app
        $saveRes = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/channels/tiktok-config', [
            'client_key' => 'tiktok_client_key_prod_123',
            'client_secret' => 'tiktok_client_secret_prod_456',
        ]);
        $saveRes->assertStatus(200);
        $this->assertDatabaseHas('platform_settings', ['key' => 'tiktok_app_config']);

        // 2. Tenant initiates TikTok OAuth redirect -> verify valid Login Kit v2 scopes (no 'im')
        Sanctum::actingAs($this->user);
        $redirectRes = $this->getJson('/api/integrations/tiktok/redirect');
        $redirectRes->assertStatus(200);
        $url = $redirectRes->json('url');
        $this->assertStringContainsString('user.info.basic', $url);
        $this->assertStringContainsString('user.info.profile', $url);
        $this->assertStringContainsString('video.upload', $url);
        $this->assertStringNotContainsString(',im,', $url);

        // 3. Callback with mock code persists token and expiry
        $callbackRes = $this->get('/api/integrations/tiktok/callback?code=mock_tiktok_code&state=csrf_' . $this->tenant->id);
        $callbackRes->assertRedirect();
        $this->assertStringContainsString('tiktok_success=connected', $callbackRes->headers->get('Location'));

        $tiktokConn = ChannelConnection::where('tenant_id', $this->tenant->id)->where('channel_type', 'tiktok')->first();
        $this->assertNotNull($tiktokConn);
        $this->assertNotEmpty($tiktokConn->decrypted_credentials['refresh_token']);
        $this->assertNotEmpty($tiktokConn->decrypted_credentials['token_expires_at']);
    }

    /**
     * Requirement 5 & 6: LinkedIn channel configuration, scopes, and callback token expiry.
     */
    public function test_linkedin_configuration_and_token_callback(): void
    {
        // 1. Super Admin configures LinkedIn app
        $saveRes = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/channels/linkedin-config', [
            'client_id' => 'linkedin_client_id_test',
            'client_secret' => 'linkedin_client_secret_test',
        ]);
        $saveRes->assertStatus(200);

        // 2. Tenant initiates LinkedIn redirect
        Sanctum::actingAs($this->user);
        $redirectRes = $this->getJson('/api/integrations/linkedin/redirect');
        $redirectRes->assertStatus(200);
        $authUrl = $redirectRes->json('auth_url');
        $this->assertStringContainsString('openid', $authUrl);
        $this->assertStringContainsString('w_member_social', $authUrl);

        // 3. Callback persists refresh_token and token_expires_at
        $statePayload = base64_encode(json_encode(['tenant_id' => $this->tenant->id]));
        $callbackRes = $this->get('/api/integrations/linkedin/callback?code=mock_linkedin_code&state=' . urlencode($statePayload));
        $callbackRes->assertRedirect();
        $this->assertStringContainsString('linkedin_connected', $callbackRes->headers->get('Location'));

        $conn = ChannelConnection::where('tenant_id', $this->tenant->id)->where('channel_type', 'linkedin')->first();
        $this->assertNotNull($conn);
        $this->assertNotEmpty($conn->decrypted_credentials['refresh_token']);
        $this->assertNotEmpty($conn->decrypted_credentials['token_expires_at']);
    }

    /**
     * Requirement 7: Super Admin manages remaining channels (Telegram, SMS, Email, Baileys).
     */
    public function test_superadmin_manages_all_remaining_channels_and_sms(): void
    {
        $payload = [
            'channels_enabled' => [
                'whatsapp_cloud' => true,
                'whatsapp_baileys' => true,
                'instagram' => true,
                'messenger' => true,
                'telegram' => true,
                'sms' => true,
                'email' => true,
                'tiktok' => true,
                'linkedin' => true,
            ],
            'sms_providers_config' => [
                'active_provider' => 'vonage',
                'providers' => [
                    'twilio' => ['account_sid' => 'AC_test', 'auth_token' => 'tok_test'],
                    'vonage' => ['api_key' => 'von_key', 'api_secret' => 'von_sec'],
                    'plivo' => ['auth_id' => 'pli_id', 'auth_token' => 'pli_tok'],
                    'messagebird' => ['api_key' => 'mb_key'],
                    'sinch' => ['service_plan_id' => 'sinch_id', 'api_token' => 'sinch_tok'],
                    'telnyx' => ['api_key' => 'tel_key'],
                ]
            ]
        ];

        $res = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/channels', $payload);
        $res->assertStatus(200);
        $res->assertJson([
            'sms_providers_config' => [
                'active_provider' => 'vonage'
            ]
        ]);

        $this->assertEquals('vonage', PlatformSetting::getSetting('sms_providers_config')['active_provider']);
    }

    /**
     * Requirement 8: Disabling a channel in Super Admin automatically disables it from all subscription plans
     * and blocks connection via PlanLimitService with CHANNEL_GLOBALLY_DISABLED.
     */
    public function test_disabling_channel_synchronizes_subscription_plans_and_blocks_connections(): void
    {
        // 1. Create multiple plans: one with indexed array, one with associative array, one with wildcard '*'
        $indexedPlan = Plan::create([
            'name' => 'Indexed Tier',
            'slug' => 'indexed-tier',
            'max_channels' => 10,
            'allowed_channels' => ['whatsapp', 'telegram', 'tiktok', 'linkedin'],
        ]);

        $associativePlan = Plan::create([
            'name' => 'Associative Tier',
            'slug' => 'associative-tier',
            'max_channels' => 10,
            'allowed_channels' => [
                'whatsapp_cloud' => 5,
                'telegram' => 2,
                'tiktok' => 3,
                'linkedin' => 1,
            ],
        ]);

        $wildcardPlan = Plan::create([
            'name' => 'Wildcard Enterprise',
            'slug' => 'wildcard-enterprise',
            'max_channels' => 20,
            'allowed_channels' => ['*'],
        ]);

        // Verify initially allowed
        $this->tenant->update(['plan_id' => $associativePlan->id]);
        $limitCheck = app(PlanLimitService::class)->canConnectChannel($this->tenant, 'tiktok');
        $this->assertTrue($limitCheck['allowed']);

        // 2. Super Admin disables 'tiktok' and 'telegram' globally
        $channelsUpdate = [
            'channels_enabled' => [
                'whatsapp_cloud' => true,
                'whatsapp_baileys' => true,
                'instagram' => true,
                'messenger' => true,
                'telegram' => false, // DISABLED
                'sms' => true,
                'email' => true,
                'tiktok' => false,   // DISABLED
                'linkedin' => true,
            ],
            'sms_providers_config' => [
                'active_provider' => 'twilio',
                'providers' => ['twilio' => []],
            ]
        ];

        $res = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/channels', $channelsUpdate);
        $res->assertStatus(200);

        // 3. Verify Plans were synchronized automatically
        $indexedPlan->refresh();
        $this->assertFalse(in_array('tiktok', $indexedPlan->allowed_channels, true));
        $this->assertFalse(in_array('telegram', $indexedPlan->allowed_channels, true));
        $this->assertTrue(in_array('whatsapp', $indexedPlan->allowed_channels, true));
        $this->assertTrue(in_array('linkedin', $indexedPlan->allowed_channels, true));

        $associativePlan->refresh();
        $this->assertEquals(0, $associativePlan->allowed_channels['tiktok']);
        $this->assertEquals(0, $associativePlan->allowed_channels['telegram']);
        $this->assertEquals(5, $associativePlan->allowed_channels['whatsapp_cloud']);
        $this->assertEquals(1, $associativePlan->allowed_channels['linkedin']);

        $wildcardPlan->refresh();
        $this->assertFalse(in_array('tiktok', $wildcardPlan->allowed_channels, true));
        $this->assertFalse(in_array('telegram', $wildcardPlan->allowed_channels, true));
        $this->assertTrue(in_array('whatsapp_cloud', $wildcardPlan->allowed_channels, true));

        // 4. Verify PlanLimitService blocks connection with CHANNEL_GLOBALLY_DISABLED
        $blockedCheck = app(PlanLimitService::class)->canConnectChannel($this->tenant, 'tiktok');
        $this->assertFalse($blockedCheck['allowed']);
        $this->assertEquals('CHANNEL_GLOBALLY_DISABLED', $blockedCheck['code']);
        $this->assertStringContainsString('TikTok', $blockedCheck['reason']);

        // 5. Verify direct connect endpoint is blocked with 403
        Sanctum::actingAs($this->user);
        $connectRes = $this->postJson('/api/integrations/tiktok/connect', [
            'name' => 'Attempting Connection',
            'handle' => '@attempt',
            'open_id' => 'attempt_id',
            'access_token' => 'attempt_token',
        ]);
        $connectRes->assertStatus(403);
        $connectRes->assertJson(['error_code' => 'CHANNEL_GLOBALLY_DISABLED']);
    }
}
