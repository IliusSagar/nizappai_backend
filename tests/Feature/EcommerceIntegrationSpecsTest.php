<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\EcommerceConnection;
use App\Models\EcommerceOrder;
use App\Models\EcommerceProduct;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Jobs\SyncEcommerceCatalogJob;
use App\Services\EmbeddingService;
use App\Http\Controllers\Integrations\EcommerceIntegrationController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EcommerceIntegrationSpecsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private EcommerceConnection $shopifyConn;
    private EcommerceConnection $wooConn;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Integration Spec Tenant',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Shop',
            'last_name' => 'Admin',
            'email' => 'admin@shoptest.com',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        $this->shopifyConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'official-store.myshopify.com',
            'credentials' => ['access_token' => 'shpat_live_token_123'],
            'status' => 'active',
            'webhook_secret' => 'whsec_local_random_secret',
        ]);

        $this->wooConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'woocommerce',
            'store_url' => 'official-woo.com',
            'credentials' => [
                'consumer_key' => 'ck_live_key_456',
                'consumer_secret' => 'cs_live_secret_789',
            ],
            'status' => 'active',
            'webhook_secret' => 'whsec_woo_random',
        ]);
    }

    /**
     * Test Shopify webhook verified with Partner App client secret from PlatformSetting (Issue 8.1).
     */
    public function test_shopify_webhook_verified_with_partner_app_secret()
    {
        $partnerSecret = 'partner_app_secret_xyz987';
        PlatformSetting::setSetting('shopify_app_config', [
            'client_id' => 'partner_client_123',
            'client_secret' => $partnerSecret,
        ]);

        $payload = [
            'id' => 999001,
            'token' => 'chk_partner_test_1',
            'abandoned_checkout_url' => 'https://official-store.myshopify.com/checkouts/chk_partner_test_1',
            'total_price' => '250.00',
            'email' => 'buyer@partnerapp.com',
            'customer' => [
                'first_name' => 'Alice',
                'last_name' => 'Smith',
                'email' => 'buyer@partnerapp.com',
            ],
            'line_items' => [
                ['title' => 'Widget Pro', 'quantity' => 1, 'price' => '250.00'],
            ],
        ];

        $rawBody = json_encode($payload);
        $hmac = base64_encode(hash_hmac('sha256', $rawBody, $partnerSecret, true));

        $res = $this->withHeaders([
            'X-Shopify-Shop-Domain' => 'official-store.myshopify.com',
            'X-Shopify-Hmac-SHA256' => $hmac,
            'X-Shopify-Topic' => 'checkouts/create',
        ])->postJson('/api/webhooks/ecommerce/shopify', $payload);

        $res->assertStatus(200);
        $res->assertJsonPath('status', 'processed');

        $this->assertDatabaseHas('contacts', [
            'tenant_id' => $this->tenant->id,
            'email' => 'buyer@partnerapp.com',
        ]);
    }

    /**
     * Test store credentials update works with nested { credentials: { ... } } and returns success: true (Issue 8.7 & 9.5).
     */
    public function test_update_credentials_accepts_nested_payload()
    {
        $res = $this->actingAs($this->user)->putJson("/api/ecommerce/stores/{$this->shopifyConn->id}", [
            'credentials' => [
                'api_key' => 'new_key_111',
                'api_secret' => 'new_secret_222',
                'access_token' => 'shpat_new_access_token',
            ],
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);

        $this->shopifyConn->refresh();
        $this->assertEquals('new_key_111', $this->shopifyConn->credentials['api_key']);
        $this->assertEquals('shpat_new_access_token', $this->shopifyConn->credentials['access_token']);
    }

    /**
     * Test store credentials update works with flat keys (backwards compatibility).
     */
    public function test_update_credentials_accepts_flat_payload()
    {
        $res = $this->actingAs($this->user)->putJson("/api/ecommerce/stores/{$this->wooConn->id}", [
            'consumer_key' => 'ck_flat_key_333',
            'consumer_secret' => 'cs_flat_secret_444',
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);

        $this->wooConn->refresh();
        $this->assertEquals('ck_flat_key_333', $this->wooConn->credentials['consumer_key']);
        $this->assertEquals('cs_flat_secret_444', $this->wooConn->credentials['consumer_secret']);
    }

    /**
     * Test empty orders API returns 0 and does NOT inject fake mock orders into DB (Issue 8.4 & 9.3).
     */
    public function test_empty_orders_does_not_inject_fake_mock_orders()
    {
        Http::fake([
            'https://official-store.myshopify.com/admin/api/2025-01/orders.json*' => Http::response([
                'orders' => []
            ], 200),
        ]);

        $controller = new EcommerceIntegrationController();
        $count = $controller->syncOrdersForConnection($this->shopifyConn);

        $this->assertEquals(0, $count);
        $this->assertDatabaseMissing('ecommerce_orders', [
            'customer_name' => 'Alexander Wright',
        ]);
        $this->assertDatabaseMissing('ecommerce_orders', [
            'customer_name' => 'Sophia Martinez',
        ]);
        $this->assertEquals(0, EcommerceOrder::where('tenant_id', $this->tenant->id)->count());
    }

    /**
     * Test WooCommerce auth fallback to query parameters when Basic Auth receives 401 (Issue 9.1).
     */
    public function test_woocommerce_auth_fallback_to_query_params_on_401()
    {
        $attemptCount = 0;
        Http::fake([
            'https://official-woo.com/wp-json/wc/v3/orders*' => function ($request) use (&$attemptCount) {
                $attemptCount++;
                // If it came without query params (Basic Auth header stripped by Apache), return 401
                if (!str_contains($request->url(), 'consumer_key=')) {
                    return Http::response(['message' => 'Consumer key missing.'], 401);
                }
                // With query params fallback, return orders
                return Http::response([
                    [
                        'id' => 8881,
                        'number' => '8881',
                        'status' => 'completed',
                        'total' => '120.00',
                        'total_tax' => '10.00',
                        'discount_total' => '0.00',
                        'currency' => 'USD',
                        'date_created_gmt' => now()->toIso8601String(),
                        'billing' => [
                            'first_name' => 'Real',
                            'last_name' => 'Customer',
                            'email' => 'real.customer@example.com',
                        ],
                        'line_items' => [
                            ['id' => 1, 'product_id' => 10, 'name' => 'Real Item', 'quantity' => 1, 'price' => 120.00, 'total' => 120.00],
                        ],
                    ]
                ], 200, ['X-WP-TotalPages' => 1]);
            },
        ]);

        $controller = new EcommerceIntegrationController();
        $count = $controller->syncOrdersForConnection($this->wooConn);

        $this->assertEquals(1, $count);
        $this->assertDatabaseHas('ecommerce_orders', [
            'tenant_id' => $this->tenant->id,
            'customer_name' => 'Real Customer',
            'external_order_id' => '8881',
        ]);
    }

    /**
     * Test Shopify cursor-based pagination uses Link header and 2025-01 version (Issue 8.2 & 8.3).
     */
    public function test_shopify_cursor_pagination_syncs_multiple_pages()
    {
        Http::fake([
            'https://official-store.myshopify.com/admin/api/2025-01/orders.json?status=any&limit=50' => Http::response([
                'orders' => [
                    [
                        'id' => 101,
                        'name' => '#101',
                        'total_price' => '50.00',
                        'financial_status' => 'paid',
                        'fulfillment_status' => 'fulfilled',
                        'customer' => ['first_name' => 'Page1', 'last_name' => 'User', 'email' => 'p1@test.com'],
                        'line_items' => [],
                    ]
                ]
            ], 200, [
                'Link' => '<https://official-store.myshopify.com/admin/api/2025-01/orders.json?limit=50&page_info=cursor_page_2>; rel="next"'
            ]),
            'https://official-store.myshopify.com/admin/api/2025-01/orders.json?status=any&limit=50&page_info=cursor_page_2' => Http::response([
                'orders' => [
                    [
                        'id' => 102,
                        'name' => '#102',
                        'total_price' => '75.00',
                        'financial_status' => 'paid',
                        'fulfillment_status' => 'fulfilled',
                        'customer' => ['first_name' => 'Page2', 'last_name' => 'User', 'email' => 'p2@test.com'],
                        'line_items' => [],
                    ]
                ]
            ], 200),
        ]);

        $controller = new EcommerceIntegrationController();
        $count = $controller->syncOrdersForConnection($this->shopifyConn);

        $this->assertEquals(2, $count);
        $this->assertDatabaseHas('ecommerce_orders', ['external_order_id' => '101']);
        $this->assertDatabaseHas('ecommerce_orders', ['external_order_id' => '102']);
    }

    /**
     * Test product creation pushes to connected Shopify store using 2025-01 (Issue 8.5).
     */
    public function test_create_product_pushes_to_shopify_api()
    {
        Http::fake([
            'https://official-store.myshopify.com/admin/api/2025-01/products.json' => Http::response([
                'product' => [
                    'id' => 777888999,
                    'title' => 'Brand New Product',
                ]
            ], 201),
        ]);

        $res = $this->actingAs($this->user)->postJson('/api/ecommerce/products', [
            'title' => 'Brand New Product',
            'price' => 49.99,
            'stock_quantity' => 10,
        ]);

        $res->assertStatus(201);
        $this->assertDatabaseHas('ecommerce_products', [
            'tenant_id' => $this->tenant->id,
            'title' => 'Brand New Product',
            'external_product_id' => '777888999',
        ]);
    }

    /**
     * Test product deletion sends DELETE request to connected Shopify store (Issue 8.5).
     */
    public function test_delete_product_calls_external_shopify_api()
    {
        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_product_id' => '999111222',
            'title' => 'Product To Delete',
            'handle' => 'product-to-delete',
            'price' => 19.99,
            'stock_quantity' => 5,
            'status' => 'active',
        ]);

        Http::fake([
            'https://official-store.myshopify.com/admin/api/2025-01/products/999111222.json' => Http::response([], 200),
        ]);

        $res = $this->actingAs($this->user)->deleteJson("/api/ecommerce/products/{$product->id}");
        $res->assertStatus(200);

        Http::assertSent(function ($request) {
            return $request->method() === 'DELETE' &&
                str_contains($request->url(), '/admin/api/2025-01/products/999111222.json');
        });

        $this->assertSoftDeleted('ecommerce_products', [
            'id' => $product->id,
        ]);
    }
}
