<?php

namespace Tests\Feature;

use App\Models\EcommerceConnection;
use App\Models\EcommerceProduct;
use App\Models\EcommerceOrder;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class EcommerceStoreFeatureTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Store Quality Test Tenant',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Store',
            'last_name' => 'Tester',
            'email' => 'tester@storequality.com',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
    }

    /**
     * 1. Test Shopify OAuth Authorization follows official docs and config.
     */
    public function test_shopify_oauth_authorization_redirect_follows_official_spec()
    {
        Config::set('services.shopify.client_id', 'test_shopify_client_env');
        Config::set('services.shopify.scopes', 'read_products,write_products,read_orders');
        Config::set('services.shopify.redirect_uri', 'https://app.whatsomni.com/api/ecommerce/oauth/shopify/callback');

        // Valid myshopify domain
        $res = $this->actingAs($this->user)->postJson('/api/ecommerce/oauth/shopify/authorize', [
            'shop' => 'my-test-store.myshopify.com',
        ]);
        $res->assertStatus(200);
        $res->assertJsonStructure(['url', 'state']);

        $authUrl = $res->json('url');
        $this->assertStringStartsWith('https://my-test-store.myshopify.com/admin/oauth/authorize?', $authUrl);
        $this->assertStringContainsString('client_id=test_shopify_client_env', $authUrl);
        $this->assertStringContainsString('scope=' . urlencode('read_products,write_products,read_orders'), $authUrl);
        $this->assertStringContainsString('redirect_uri=' . urlencode('https://app.whatsomni.com/api/ecommerce/oauth/shopify/callback'), $authUrl);

        // Invalid shop domains should be rejected per Shopify official regex
        $invalidRes = $this->actingAs($this->user)->postJson('/api/ecommerce/oauth/shopify/authorize', [
            'shop' => 'evil.com',
        ]);
        $invalidRes->assertStatus(422);

        $invalidRes2 = $this->actingAs($this->user)->postJson('/api/ecommerce/oauth/shopify/authorize', [
            'shop' => '-invalid-.myshopify.com',
        ]);
        $invalidRes2->assertStatus(422);
    }

    /**
     * 2. Test Shopify OAuth Callback strictly validates HMAC, state domain match, and exchanges token.
     */
    public function test_shopify_oauth_callback_security_and_token_exchange()
    {
        Config::set('services.shopify.client_id', 'test_client_id');
        Config::set('services.shopify.client_secret', 'test_client_secret');
        Config::set('services.shopify.webhook_url', 'https://app.whatsomni.com/api/webhooks/ecommerce/shopify');
        Config::set('services.shopify.api_version', '2025-01');

        $shop = 'verified-store.myshopify.com';
        $statePayload = json_encode([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'shop' => $shop,
            'nonce' => Str::random(16),
            'expires_at' => now()->addMinutes(30)->timestamp,
        ]);
        $stateToken = bin2hex(Crypt::encryptString($statePayload));

        $query = [
            'code' => 'auth_code_from_shopify_123',
            'shop' => $shop,
            'state' => $stateToken,
            'timestamp' => (string) time(),
        ];

        // Generate official Shopify HMAC over query parameters
        $sortedQuery = $query;
        ksort($sortedQuery);
        $queryString = http_build_query($sortedQuery);
        $hmac = hash_hmac('sha256', $queryString, 'test_client_secret');
        $query['hmac'] = $hmac;

        // Mock token exchange and webhook registration HTTP requests
        Http::fake([
            "https://{$shop}/admin/oauth/access_token" => Http::response([
                'access_token' => 'shpat_official_token_abcdef',
                'scope' => 'read_products,read_orders',
            ], 200),
            "https://{$shop}/admin/api/2025-01/webhooks.json" => Http::response([
                'webhook' => ['id' => 12345]
            ], 201),
        ]);

        $response = $this->get('/api/ecommerce/oauth/shopify/callback?' . http_build_query($query));
        $response->assertStatus(302); // Redirect to frontend success page

        // Connection created for tenant
        $conn = EcommerceConnection::where('tenant_id', $this->tenant->id)
            ->where('platform', 'shopify')
            ->first();

        $this->assertNotNull($conn);
        $this->assertEquals($shop, $conn->store_url);
        $this->assertEquals('active', $conn->status);
        $this->assertEquals('shpat_official_token_abcdef', $conn->credentials['access_token']);
    }

    /**
     * 3. Test Shopify OAuth Callback rejects state domain mismatch (anti-tamper).
     */
    public function test_shopify_oauth_callback_rejects_domain_mismatch()
    {
        Config::set('services.shopify.client_id', 'test_client_id');
        Config::set('services.shopify.client_secret', 'test_client_secret');

        $statePayload = json_encode([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'shop' => 'store-a.myshopify.com',
            'nonce' => Str::random(16),
            'expires_at' => now()->addMinutes(30)->timestamp,
        ]);
        $stateToken = bin2hex(Crypt::encryptString($statePayload));

        $query = [
            'code' => 'auth_code_123',
            'shop' => 'store-b.myshopify.com', // Manipulated callback shop
            'state' => $stateToken,
            'timestamp' => (string) time(),
        ];

        $sortedQuery = $query;
        ksort($sortedQuery);
        $queryString = http_build_query($sortedQuery);
        $query['hmac'] = hash_hmac('sha256', $queryString, 'test_client_secret');

        $response = $this->get('/api/ecommerce/oauth/shopify/callback?' . http_build_query($query));
        $response->assertStatus(302);
        $response->assertRedirect();
        $this->assertStringContainsString('oauth_error', (string) $response->headers->get('Location'));
    }

    /**
     * 4. Test WooCommerce OAuth Authorization follows official WC-Auth v1 spec and config.
     */
    public function test_woocommerce_oauth_authorization_redirect_follows_official_spec()
    {
        Config::set('services.woocommerce.app_name', 'WhatsOmni Commerce');
        Config::set('services.woocommerce.scopes', 'read_write');
        Config::set('services.woocommerce.return_url', 'https://app.whatsomni.com/admin/integrations/ecommerce?platform=woocommerce');
        Config::set('services.woocommerce.redirect_uri', 'https://app.whatsomni.com/api/ecommerce/oauth/woocommerce/callback');

        $res = $this->actingAs($this->user)->postJson('/api/ecommerce/oauth/woocommerce/authorize', [
            'store_url' => 'https://mystore.example.com',
        ]);
        $res->assertStatus(200);
        $res->assertJsonStructure(['url', 'state']);

        $authUrl = $res->json('url');
        $this->assertStringStartsWith('https://mystore.example.com/wc-auth/v1/authorize?', $authUrl);
        $this->assertStringContainsString('app_name=' . urlencode('WhatsOmni Commerce'), $authUrl);
        $this->assertStringContainsString('scope=read_write', $authUrl);
        $this->assertStringContainsString('return_url=' . urlencode('https://app.whatsomni.com/admin/integrations/ecommerce?platform=woocommerce'), $authUrl);
        $this->assertStringContainsString('callback_url=' . urlencode('https://app.whatsomni.com/api/ecommerce/oauth/woocommerce/callback'), $authUrl);
    }

    /**
     * 5. Test WooCommerce callback saves credentials and redirects cleanly.
     */
    public function test_woocommerce_oauth_callback_and_connection()
    {
        Config::set('services.woocommerce.return_url', 'https://app.whatsomni.com/admin/integrations/ecommerce');

        $statePayload = json_encode([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'store_url' => 'mystore.example.com',
            'raw_url' => 'https://mystore.example.com',
            'expires_at' => now()->addMinutes(30)->timestamp,
        ]);
        $stateToken = Crypt::encryptString($statePayload);

        $payload = [
            'consumer_key' => 'ck_official_wc_key_123',
            'consumer_secret' => 'cs_official_wc_secret_456',
            'key_id' => 99,
            'user_id' => 1,
        ];

        // WooCommerce sends POST webhook callback with state query parameter
        $response = $this->postJson('/api/ecommerce/oauth/woocommerce/callback?state=' . urlencode($stateToken), $payload);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $conn = EcommerceConnection::where('tenant_id', $this->tenant->id)
            ->where('platform', 'woocommerce')
            ->first();

        $this->assertNotNull($conn);
        $this->assertEquals('mystore.example.com', $conn->store_url);
        $this->assertEquals('ck_official_wc_key_123', $conn->credentials['consumer_key']);
        $this->assertEquals('cs_official_wc_secret_456', $conn->credentials['consumer_secret']);
    }

    /**
     * 6. Test EcommerceConnection helper methods (getCleanStoreDomain, getBaseApiUrl).
     */
    public function test_ecommerce_connection_helper_methods()
    {
        $conn1 = new EcommerceConnection([
            'platform' => 'shopify',
            'store_url' => 'https://test-shop.myshopify.com/',
        ]);
        $this->assertEquals('test-shop.myshopify.com', $conn1->getCleanStoreDomain());
        $this->assertEquals('https://test-shop.myshopify.com', $conn1->getBaseApiUrl());

        $conn2 = new EcommerceConnection([
            'platform' => 'woocommerce',
            'store_url' => 'http://insecure-store.com',
        ]);
        $this->assertEquals('insecure-store.com', $conn2->getCleanStoreDomain());
        $this->assertEquals('http://insecure-store.com', $conn2->getBaseApiUrl());

        $conn3 = new EcommerceConnection([
            'platform' => 'shopify',
            'store_url' => 'bare-domain.myshopify.com',
        ]);
        $this->assertEquals('bare-domain.myshopify.com', $conn3->getCleanStoreDomain());
        $this->assertEquals('https://bare-domain.myshopify.com', $conn3->getBaseApiUrl());
    }

    /**
     * 7. Test complete Store lifecycle (connect, status, updateCredentials, manual sync, disconnect).
     */
    public function test_store_connection_lifecycle_for_tenant()
    {
        // A. Connect Store
        $connectRes = $this->actingAs($this->user)->postJson('/api/integrations/ecommerce/connect', [
            'platform' => 'shopify',
            'store_url' => 'lifecycle-store.myshopify.com',
            'credentials' => [
                'access_token' => 'shpat_initial_token',
            ],
        ]);
        $connectRes->assertStatus(200);
        $connId = $connectRes->json('connection.id');

        // B. Query Status
        $statusRes = $this->actingAs($this->user)->getJson('/api/integrations/ecommerce/status');
        $statusRes->assertStatus(200);
        $statusRes->assertJsonFragment([
            'id' => (string) $connId,
            'platform' => 'shopify',
            'store_url' => 'lifecycle-store.myshopify.com',
            'status' => 'active',
        ]);

        // C. Update Credentials via dedicated platform route
        $updateRes = $this->actingAs($this->user)->postJson("/api/ecommerce/stores/{$connId}/credentials", [
            'credentials' => [
                'access_token' => 'shpat_updated_token_999',
            ],
        ]);
        $updateRes->assertStatus(200);
        $this->assertEquals('shpat_updated_token_999', EcommerceConnection::find($connId)->credentials['access_token']);

        // Create sample product and order linked to this connection
        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $connId,
            'external_product_id' => 'prod_test_1',
            'title' => 'Test Item',
            'price' => 50.00,
        ]);

        EcommerceOrder::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $connId,
            'external_order_id' => 'ord_test_1',
            'order_number' => '#1001',
            'customer_name' => 'John Doe',
            'customer_email' => 'customer@example.com',
            'total_price' => 50.00,
            'financial_status' => 'paid',
            'fulfillment_status' => 'unfulfilled',
            'items_summary' => [['title' => 'Test Item', 'quantity' => 1]],
            'external_created_at' => now(),
            'currency' => 'USD',
            'status' => 'open',
        ]);

        $this->assertGreaterThanOrEqual(1, EcommerceProduct::where('ecommerce_connection_id', $connId)->count());
        $this->assertEquals(1, EcommerceOrder::where('ecommerce_connection_id', $connId)->count());

        // D. Disconnect Store via dedicated platform route
        $disconnectRes = $this->actingAs($this->user)->deleteJson("/api/ecommerce/stores/{$connId}");
        $disconnectRes->assertStatus(200);
        $disconnectRes->assertJson(['success' => true]);

        // Assert connection and associated items cleaned up
        $this->assertNull(EcommerceConnection::find($connId));
        $this->assertEquals(0, EcommerceProduct::where('ecommerce_connection_id', $connId)->count());
        $this->assertEquals(0, EcommerceOrder::where('ecommerce_connection_id', $connId)->count());
    }
}
