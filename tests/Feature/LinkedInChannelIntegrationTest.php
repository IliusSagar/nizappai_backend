<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\ChannelConnection;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LinkedInChannelIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Tenant $tenant;
    protected Admin $admin;
    protected Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->plan = Plan::create([
            'name' => 'Professional',
            'slug' => 'pro',
            'price' => 49,
            'max_channels' => 10,
            'allowed_channels' => ['linkedin' => 5],
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'LinkedIn Test Workspace',
            'plan_id' => $this->plan->id,
            'status' => 'active',
        ]);

        $this->user = User::create([
            'first_name' => 'LinkedIn',
            'last_name' => 'Tester',
            'email' => 'tester@linkedin-flow.io',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
        ]);

        $role = AdminRole::firstOrCreate(
            ['name' => 'Super Admin'],
            ['permissions' => ['*']]
        );

        $this->admin = Admin::create([
            'role_id' => $role->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'admin@linkedin-flow.io',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
    }

    /**
     * Test Superadmin configuring LinkedIn Developer App credentials without canAccessTenant error.
     */
    public function test_superadmin_can_save_linkedin_developer_app_settings()
    {
        $response = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/channels/linkedin-config', [
            'client_id' => '772b77zvkwt92b',
            'client_secret' => 'AQEDSTxyz123',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'client_id' => '772b77zvkwt92b',
            'has_secret' => true,
        ]);

        $this->assertDatabaseHas('platform_settings', [
            'key' => 'linkedin_app_config',
        ]);
    }

    /**
     * Test querying LinkedIn status requires auth.
     */
    public function test_linkedin_status_requires_auth()
    {
        $response = $this->getJson('/api/integrations/linkedin/status');
        $response->assertStatus(401);
    }

    /**
     * Test status returns connected state.
     */
    public function test_linkedin_status_returns_details()
    {
        // 1. Initially disconnected
        $response = $this->actingAs($this->user)->getJson('/api/integrations/linkedin/status');
        $response->assertStatus(200);
        $response->assertJson(['connected' => false]);

        // 2. Connected
        ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'linkedin',
            'name' => 'Company LinkedIn Page',
            'status' => 'connected',
            'credentials' => [
                'author_type' => 'organization',
                'author_urn' => 'urn:li:organization:123456',
                'author_name' => 'Company LinkedIn Page',
                'access_token' => 'mock_token',
            ],
        ]);

        $response = $this->actingAs($this->user)->getJson('/api/integrations/linkedin/status');
        $response->assertStatus(200);
        $response->assertJson([
            'connected' => true,
            'name' => 'Company LinkedIn Page',
            'author_urn' => 'urn:li:organization:123456',
        ]);
    }

    /**
     * Test manual connection of LinkedIn channel.
     */
    public function test_linkedin_manual_connect()
    {
        $response = $this->actingAs($this->user)->postJson('/api/integrations/linkedin/connect', [
            'name' => 'My Brand LinkedIn',
            'author_type' => 'organization',
            'author_urn' => '12345678',
            'access_token' => 'mock_token_abcdef',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'LinkedIn account connected successfully.',
            'connection' => [
                'name' => 'My Brand LinkedIn',
                'author_urn' => 'urn:li:organization:12345678',
            ],
        ]);

        $this->assertDatabaseHas('channel_connections', [
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'linkedin',
            'name' => 'My Brand LinkedIn',
        ]);
    }

    /**
     * Test LinkedIn OAuth redirect generation.
     */
    public function test_linkedin_oauth_redirect()
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'linkedin_app_config'],
            ['value' => ['client_id' => '772b77zvkwt92b', 'client_secret' => 'AQEDSTxyz123']]
        );

        $response = $this->actingAs($this->user)->getJson('/api/integrations/linkedin/redirect');
        $response->assertStatus(200);
        $response->assertJsonStructure(['auth_url']);
        $this->assertStringContainsString('https://www.linkedin.com/oauth/v2/authorization', $response->json('auth_url'));
        $this->assertStringContainsString('client_id=772b77zvkwt92b', $response->json('auth_url'));
    }

    /**
     * Test LinkedIn OAuth callback with mock code connects successfully.
     */
    public function test_linkedin_oauth_callback_with_mock_code()
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'linkedin_app_config'],
            ['value' => ['client_id' => '772b77zvkwt92b', 'client_secret' => 'AQEDSTxyz123']]
        );

        $state = base64_encode(json_encode([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
        ]));

        $response = $this->get('/api/integrations/linkedin/callback?' . http_build_query([
            'code' => 'mock_linkedin_code',
            'state' => $state,
        ]));

        $response->assertStatus(302);
        $this->assertStringContainsString('success=linkedin_connected', $response->headers->get('Location'));

        $this->assertDatabaseHas('channel_connections', [
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'linkedin',
            'status' => 'connected',
        ]);
    }

    /**
     * Test disconnecting deletes the LinkedIn channel connection.
     */
    public function test_linkedin_disconnect()
    {
        $conn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'linkedin',
            'name' => 'To Be Disconnected',
            'status' => 'connected',
            'credentials' => ['access_token' => 'mock_token'],
        ]);

        $response = $this->actingAs($this->user)->deleteJson('/api/integrations/linkedin/disconnect/' . $conn->id);
        $response->assertStatus(200);
        $this->assertDatabaseMissing('channel_connections', ['id' => $conn->id]);
    }
}
