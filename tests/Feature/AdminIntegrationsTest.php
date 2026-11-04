<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\PlatformSetting;

class AdminIntegrationsTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $role;

    protected function setUp(): void
    {
        parent::setUp();

        $this->role = AdminRole::create([
            'name' => 'Super Admin',
            'permissions' => ['*'],
        ]);

        $this->admin = Admin::create([
            'role_id' => $this->role->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'admin_integrations_test@whatsomni.com',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
    }

    /**
     * Test admin can fetch integrations configuration.
     */
    public function test_admin_can_fetch_integrations_config(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/integrations');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'integrations_enabled_config' => [
                    'google_sheets',
                    'google_calendar',
                    'zoom',
                    'teams',
                    'hubspot',
                    'salesforce',
                    'zoho',
                    'shopify',
                    'woocommerce'
                ],
                'env_status' => [
                    'google_sheets',
                    'google_calendar',
                    'zoom',
                    'teams',
                    'hubspot',
                    'salesforce',
                    'zoho',
                    'shopify',
                    'woocommerce'
                ]
            ]);
    }

    /**
     * Test admin can update integrations configuration.
     */
    public function test_admin_can_update_integrations_config(): void
    {
        $payload = [
            'integrations_enabled_config' => [
                'google_sheets' => true,
                'google_calendar' => false,
                'zoom' => true,
                'teams' => false,
                'hubspot' => true,
                'salesforce' => false,
                'zoho' => true,
                'shopify' => false,
                'woocommerce' => true
            ]
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/integrations', $payload);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'message' => 'Integrations configuration saved successfully.'
            ]);

        $this->assertDatabaseHas('platform_settings', [
            'key' => 'integrations_enabled_config'
        ]);
    }

    /**
     * Test admin can fetch and update Zoom and Teams database configurations.
     */
    public function test_admin_can_fetch_and_update_meeting_integrations_config(): void
    {
        // 1. Fetch initial meetings config
        $fetchRes = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/integrations/meetings-config');

        $fetchRes->assertStatus(200)
            ->assertJsonStructure([
                'default_redirect_uri',
                'zoom' => ['client_id', 'has_secret', 'client_secret_masked', 'redirect_uri', 'is_configured', 'source'],
                'teams' => ['client_id', 'has_secret', 'client_secret_masked', 'tenant_id', 'redirect_uri', 'is_configured', 'source'],
            ]);

        // 2. Save Zoom config to database
        $zoomSave = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/integrations/meetings-config', [
                'provider' => 'zoom',
                'client_id' => 'zoom_db_client_123',
                'client_secret' => 'zoom_super_secret_xyz',
                'redirect_uri' => 'https://custom.whatsomni.com/api/integrations/meetings/callback',
            ]);

        $zoomSave->assertStatus(200)
            ->assertJsonFragment([
                'success' => true,
                'message' => 'Zoom credentials saved to database successfully.'
            ]);

        // Verify PlatformSetting exists and secret is encrypted
        $zoomSetting = PlatformSetting::where('key', 'zoom_app_config')->first();
        $this->assertNotNull($zoomSetting);
        // Raw DB string should not contain the plaintext secret
        $rawAttributes = $zoomSetting->getAttributes();
        $this->assertStringNotContainsString('zoom_super_secret_xyz', $rawAttributes['value']);
        // Decrypted via accessor
        $this->assertEquals('zoom_super_secret_xyz', $zoomSetting->value['client_secret']);
        $this->assertEquals('zoom_db_client_123', $zoomSetting->value['client_id']);

        // 3. Save Teams config to database
        $teamsSave = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/integrations/meetings-config', [
                'provider' => 'teams',
                'client_id' => 'teams_db_client_456',
                'client_secret' => 'teams_secret_abc',
                'tenant_id' => 'organizations',
            ]);

        $teamsSave->assertStatus(200)
            ->assertJsonFragment([
                'success' => true,
                'message' => 'Teams credentials saved to database successfully.'
            ]);

        // 4. Fetch meetings config again and verify database values
        $fetchUpdated = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/integrations/meetings-config');

        $fetchUpdated->assertStatus(200);
        $this->assertEquals('zoom_db_client_123', $fetchUpdated->json('zoom.client_id'));
        $this->assertTrue($fetchUpdated->json('zoom.has_secret'));
        $this->assertTrue($fetchUpdated->json('zoom.is_configured'));
        $this->assertEquals('database', $fetchUpdated->json('zoom.source'));

        $this->assertEquals('teams_db_client_456', $fetchUpdated->json('teams.client_id'));
        $this->assertTrue($fetchUpdated->json('teams.has_secret'));
        $this->assertEquals('organizations', $fetchUpdated->json('teams.tenant_id'));
        $this->assertTrue($fetchUpdated->json('teams.is_configured'));
        $this->assertEquals('database', $fetchUpdated->json('teams.source'));

        // 5. Verify /admin/integrations env_status now reports zoom and teams as true from database
        $integrationsRes = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/integrations');

        $this->assertTrue($integrationsRes->json('env_status.zoom'));
        $this->assertTrue($integrationsRes->json('env_status.teams'));
    }

    /**
     * Test admin can fetch and update CRM and Ecommerce configurations.
     */
    public function test_admin_can_fetch_and_update_all_crm_and_ecommerce_configs(): void
    {
        // 1. HubSpot
        $hsRes = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/integrations/app-config', [
                'provider' => 'hubspot',
                'client_id' => 'hs_client_id_999',
                'client_secret' => 'hs_secret_super_secure',
            ]);
        $hsRes->assertStatus(200)->assertJsonFragment(['success' => true]);

        $hsFetch = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/integrations/app-config/hubspot');
        $hsFetch->assertStatus(200);
        $this->assertEquals('hs_client_id_999', $hsFetch->json('client_id'));
        $this->assertTrue($hsFetch->json('has_secret'));
        $this->assertTrue($hsFetch->json('is_configured'));

        // 2. Shopify
        $shopifyRes = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/integrations/app-config', [
                'provider' => 'shopify',
                'client_id' => 'shopify_api_key_777',
                'client_secret' => 'shopify_secret_888',
                'scopes' => 'read_products,write_products,read_orders',
            ]);
        $shopifyRes->assertStatus(200)->assertJsonFragment(['success' => true]);

        $shopifyFetch = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/integrations/app-config/shopify');
        $shopifyFetch->assertStatus(200);
        $this->assertEquals('shopify_api_key_777', $shopifyFetch->json('client_id'));
        $this->assertTrue($shopifyFetch->json('has_secret'));

        // 3. Google
        $googleRes = $this->actingAs($this->admin, 'admin')
            ->putJson('/api/admin/integrations/app-config', [
                'provider' => 'google',
                'client_id' => 'google_client_111.apps.googleusercontent.com',
                'client_secret' => 'GOCSPX-secret111',
            ]);
        $googleRes->assertStatus(200)->assertJsonFragment(['success' => true]);

        $googleFetch = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/integrations/app-config/google');
        $googleFetch->assertStatus(200);
        $this->assertEquals('google_client_111.apps.googleusercontent.com', $googleFetch->json('client_id'));
        $this->assertTrue($googleFetch->json('has_secret'));
    }

    /**
     * Test admin can test integration configurations via test-config endpoint.
     */
    public function test_admin_can_test_integration_configs(): void
    {
        // 1. Shopify test
        $shopifyTest = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/integrations/test-config', [
                'provider' => 'shopify',
                'client_id' => 'shpca_test_12345',
            ]);
        $shopifyTest->assertStatus(200)->assertJsonFragment(['success' => true]);

        // 2. WooCommerce test
        $wooTest = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/integrations/test-config', [
                'provider' => 'woocommerce',
                'app_name' => 'WhatsOmni Store',
            ]);
        $wooTest->assertStatus(200)->assertJsonFragment(['success' => true]);

        // 3. Missing credentials should return 422
        $missingGoogle = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/integrations/test-config', [
                'provider' => 'google',
                'client_id' => '',
                'client_secret' => '',
            ]);
        $missingGoogle->assertStatus(422)->assertJsonFragment(['success' => false]);
    }
}
