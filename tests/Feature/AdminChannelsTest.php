<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\PlatformSetting;

class AdminChannelsTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $role;

    protected function setUp(): void
    {
        parent::setUp();

        // Create admin role
        $this->role = AdminRole::create([
            'name' => 'Super Admin',
            'permissions' => ['*'],
        ]);

        // Create an admin user
        $this->admin = Admin::create([
            'role_id' => $this->role->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'admin_channels_test@whatsomni.com',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
    }

    /**
     * Test admin can fetch default channels configurations.
     */
    public function test_admin_can_fetch_channels_config(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/channels');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'channels_enabled',
                'sms_providers_config' => [
                    'active_provider',
                    'providers'
                ]
            ]);
    }

    /**
     * Test admin can update channels and sms configuration settings.
     */
    public function test_admin_can_update_channels_config(): void
    {
        $payload = [
            'channels_enabled' => [
                'whatsapp_cloud' => true,
                'whatsapp_baileys' => true,
                'sms' => false,
                'email' => true,
                'instagram' => false,
                'messenger' => false,
                'telegram' => false,
            ],
            'sms_providers_config' => [
                'active_provider' => 'twilio',
                'providers' => [
                    'twilio' => [
                        'twilio_account_sid' => 'ACtest_sid',
                        'twilio_auth_token' => 'test_token',
                        'twilio_phone_number' => '+12345',
                    ],
                    'vonage' => [
                        'vonage_api_key' => '',
                        'vonage_api_secret' => '',
                        'vonage_phone_number' => '',
                    ],
                    'messagebird' => [
                        'messagebird_access_key' => '',
                        'messagebird_originator' => '',
                    ],
                    'plivo' => [
                        'plivo_auth_id' => '',
                        'plivo_auth_token' => '',
                        'plivo_phone_number' => '',
                    ],
                    'sinch' => [
                        'sinch_service_plan_id' => '',
                        'sinch_api_token' => '',
                        'sinch_phone_number' => '',
                    ],
                    'telnyx' => [
                        'telnyx_api_key' => '',
                        'telnyx_phone_number' => '',
                    ]
                ]
            ]
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/channels', $payload);

        $response->assertStatus(200);
        $this->assertStringContainsString('Channels settings saved successfully', $response->json('message'));

        $this->assertDatabaseHas('platform_settings', [
            'key' => 'channels_enabled'
        ]);

        $this->assertDatabaseHas('platform_settings', [
            'key' => 'sms_providers_config'
        ]);
    }

    /**
     * Test admin can test Twilio SMS gateway connection with mock SID.
     */
    public function test_admin_can_test_twilio_sms_gateway(): void
    {
        $payload = [
            'provider' => 'twilio',
            'credentials' => [
                'twilio_account_sid' => 'mock_sid',
                'twilio_auth_token' => 'mock_token',
                'twilio_phone_number' => '+12345',
            ],
            'recipient' => '+19998887777',
            'message' => 'This is a test message from WhatsOmni setup.',
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/channels/test-sms', $payload);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'success' => true
            ]);
    }

    /**
     * Test admin can fetch channel connection modes and Meta embedded config.
     */
    public function test_admin_can_fetch_channel_connection_modes(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/channels/connection-modes');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'connection_modes' => [
                    'whatsapp_cloud',
                    'instagram',
                    'messenger',
                ],
                'meta_config' => [
                    'app_id',
                    'app_secret',
                    'has_secret',
                    'whatsapp_config_id',
                    'instagram_config_id',
                    'messenger_config_id',
                ],
            ]);
    }

    /**
     * Test admin cannot enable Embedded Signup without configured Meta App credentials.
     */
    public function test_admin_cannot_enable_embedded_mode_without_meta_credentials(): void
    {
        // Ensure no Meta config exists
        PlatformSetting::whereIn('key', ['meta_embedded_config', 'facebook_client_id', 'facebook_client_secret'])->delete();

        $payload = [
            'connection_modes' => [
                'whatsapp_cloud' => 'embedded',
            ],
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/channels/connection-modes', $payload);

        $response->assertStatus(422)
            ->assertJsonFragment([
                'message' => 'Cannot enable Meta Embedded Signup until Meta App ID and App Secret are configured in Meta Settings.',
            ]);
    }

    /**
     * Test admin can enable embedded mode when Meta App is configured.
     */
    public function test_admin_can_update_connection_modes_with_meta_config(): void
    {
        $payload = [
            'connection_modes' => [
                'whatsapp_cloud' => 'both',
                'instagram' => 'embedded',
                'messenger' => 'manual',
            ],
            'meta_config' => [
                'app_id' => '123456789012345',
                'app_secret' => 'meta_app_secret_test',
                'whatsapp_config_id' => 'wa_cfg_999',
            ],
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/channels/connection-modes', $payload);

        $response->assertStatus(200)
            ->assertJsonPath('connection_modes.whatsapp_cloud', 'both')
            ->assertJsonPath('connection_modes.instagram', 'embedded')
            ->assertJsonPath('connection_modes.messenger', 'manual')
            ->assertJsonPath('meta_config.has_secret', true);
    }

    /**
     * Test admin can fetch and update TikTok App developer configuration.
     */
    public function test_admin_can_manage_tiktok_app_config(): void
    {
        // 1. Update config
        $updateResponse = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/channels/tiktok-config', [
                'client_key' => 'tiktok_client_key_123',
                'client_secret' => 'tiktok_secret_xyz',
            ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('client_key', 'tiktok_client_key_123')
            ->assertJsonPath('has_secret', true);

        // 2. Fetch config
        $fetchResponse = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/channels/tiktok-config');

        $fetchResponse->assertStatus(200)
            ->assertJsonPath('client_key', 'tiktok_client_key_123')
            ->assertJsonPath('has_secret', true);

        // 3. Update without secret retains previous secret
        $retainResponse = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/channels/tiktok-config', [
                'client_key' => 'tiktok_client_key_updated',
                'client_secret' => null,
            ]);

        $retainResponse->assertStatus(200)
            ->assertJsonPath('client_key', 'tiktok_client_key_updated')
            ->assertJsonPath('has_secret', true);
    }

    /**
     * Test admin can fetch and update LinkedIn App developer configuration.
     */
    public function test_admin_can_manage_linkedin_app_config(): void
    {
        // 1. Update config
        $updateResponse = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/channels/linkedin-config', [
                'client_id' => 'linkedin_client_id_777',
                'client_secret' => 'linkedin_secret_888',
            ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('client_id', 'linkedin_client_id_777')
            ->assertJsonPath('has_secret', true);

        // 2. Fetch config
        $fetchResponse = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/channels/linkedin-config');

        $fetchResponse->assertStatus(200)
            ->assertJsonPath('client_id', 'linkedin_client_id_777')
            ->assertJsonPath('has_secret', true);
    }

    /**
     * Test channel manager honors global channel toggle.
     */
    public function test_channel_manager_blocks_globally_disabled_channels(): void
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'channels_enabled'],
            ['value' => [
                'whatsapp_cloud' => false,
                'whatsapp_baileys' => true,
                'instagram' => true,
                'messenger' => true,
                'telegram' => true,
                'sms' => true,
                'email' => true,
                'tiktok' => true,
                'linkedin' => true,
            ]]
        );

        $manager = app(\App\Services\Channels\ChannelManager::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Channel [whatsapp_cloud] is globally disabled by platform administrator.');

        $manager->driver('whatsapp_cloud');
    }

    /**
     * Test tenant can fetch enabled channels and connection modes endpoint.
     */
    public function test_tenant_can_fetch_enabled_channels_and_connection_modes(): void
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'channel_connection_modes'],
            ['value' => [
                'whatsapp_cloud' => 'manual',
                'instagram' => 'embedded',
                'messenger' => 'both',
            ]]
        );

        $response = $this->getJson('/api/channels/enabled');

        $response->assertStatus(200)
            ->assertJsonPath('connection_modes.whatsapp_cloud', 'manual')
            ->assertJsonPath('connection_modes.instagram', 'embedded')
            ->assertJsonPath('connection_modes.messenger', 'both')
            ->assertJsonPath('channels.whatsapp_cloud', true);
    }
}
