<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IntegrationCredentialsEncryptionTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $role = \App\Models\AdminRole::firstOrCreate(['name' => 'Super Admin'], [
            'permissions' => ['*'],
        ]);

        $this->admin = Admin::firstOrCreate(['email' => 'admin_test_enc@whatsomni.com'], [
            'role_id' => $role->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'password' => bcrypt('admin123456'),
            'status' => 'active',
        ]);

        $this->tenant = Tenant::create(['company_name' => 'Test Corp']);
        $this->user = User::create([
            'first_name' => 'Integration',
            'last_name' => 'Tester',
            'email' => 'tester@testcorp.com',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
        ]);
    }

    /**
     * Test recursive AES-256 encryption in PlatformSetting model.
     */
    public function test_platform_setting_encrypts_sensitive_secrets_in_database()
    {
        $rawSecret = 'google_ultra_secret_client_key_987654321';
        PlatformSetting::setSetting('google_app_config', [
            'client_id' => '123456789.apps.googleusercontent.com',
            'client_secret' => $rawSecret,
            'redirect_uri' => 'https://whatsomni.com/callback',
        ]);

        // Verify raw database row contains encrypted ciphertext, NOT plaintext
        $rawRow = DB::table('platform_settings')->where('key', 'google_app_config')->first();
        $this->assertNotNull($rawRow);

        $decodedRaw = json_decode($rawRow->value, true);
        $this->assertEquals('123456789.apps.googleusercontent.com', $decodedRaw['client_id']);
        $this->assertNotEquals($rawSecret, $decodedRaw['client_secret']);

        // Decrypting the raw ciphertext using Crypt must yield the original secret
        $decryptedSecret = Crypt::decryptString($decodedRaw['client_secret']);
        $this->assertEquals($rawSecret, $decryptedSecret);

        // Accessing via model automatically decrypts
        $fetchedSetting = PlatformSetting::getSetting('google_app_config');
        $this->assertEquals($rawSecret, $fetchedSetting['client_secret']);
    }

    /**
     * Test superadmin can fetch and update integration credentials with masked secret.
     */
    public function test_admin_can_view_and_update_integration_credentials()
    {
        // 1. Initial save of HubSpot credentials
        $response = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/integrations/app-config', [
            'provider' => 'hubspot',
            'client_id' => 'hubspot_client_id_123',
            'client_secret' => 'hubspot_super_secret_456',
            'redirect_uri' => 'https://example.com/oauth/hubspot/callback',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);

        // 2. Fetch app-config as admin and verify secret is masked
        $getRes = $this->actingAs($this->admin, 'admin')->getJson('/api/admin/integrations/app-config/hubspot');
        $getRes->assertStatus(200);
        $getRes->assertJsonPath('client_id', 'hubspot_client_id_123');
        $getRes->assertJsonPath('has_secret', true);
        $getRes->assertJsonPath('client_secret_masked', 'hubs••••••••_456');

        // 3. Update client_id while retaining secret via masked placeholder
        $updateRes = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/integrations/app-config', [
            'provider' => 'hubspot',
            'client_id' => 'hubspot_client_id_updated',
            'client_secret' => '••••••••',
        ]);

        $updateRes->assertStatus(200);

        // Verify underlying secret is preserved
        $preservedSetting = PlatformSetting::getSetting('hubspot_app_config');
        $this->assertEquals('hubspot_client_id_updated', $preservedSetting['client_id']);
        $this->assertEquals('hubspot_super_secret_456', $preservedSetting['client_secret']);
    }

    /**
     * Test Zoom & Teams credentials storage and retrieval.
     */
    public function test_zoom_and_teams_credentials_flow()
    {
        // 1. Zoom
        $zoomRes = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/integrations/app-config', [
            'provider' => 'zoom',
            'client_id' => 'zoom_client_id_xyz',
            'client_secret' => 'zoom_secret_789',
        ]);
        $zoomRes->assertStatus(200);

        $zoomConfig = PlatformSetting::getSetting('zoom_app_config');
        $this->assertEquals('zoom_client_id_xyz', $zoomConfig['client_id']);
        $this->assertEquals('zoom_secret_789', $zoomConfig['client_secret']);

        // 2. Teams
        $teamsRes = $this->actingAs($this->admin, 'admin')->putJson('/api/admin/integrations/app-config', [
            'provider' => 'teams',
            'client_id' => 'teams_app_id_abc',
            'client_secret' => 'teams_secret_123',
            'tenant_id' => 'organizations',
        ]);
        $teamsRes->assertStatus(200);

        $teamsConfig = PlatformSetting::getSetting('teams_app_config');
        $this->assertEquals('teams_app_id_abc', $teamsConfig['client_id']);
        $this->assertEquals('teams_secret_123', $teamsConfig['client_secret']);
        $this->assertEquals('organizations', $teamsConfig['tenant_id']);
    }
}
