<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\EcommerceAbandonedCart;
use App\Models\EcommerceConnection;
use App\Models\EcommerceOrder;
use App\Models\EcommerceProduct;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Jobs\SyncEcommerceCatalogJob;
use App\Services\EmbeddingService;
use App\Services\PlanLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlanEcommerceLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected Plan $plan;
    protected Tenant $tenant;
    protected User $user;
    protected PlanLimitService $limitService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->limitService = app(PlanLimitService::class);

        // Create a plan with strict ecommerce caps for testing
        $this->plan = Plan::create([
            'name' => 'Ecommerce Basic Plan',
            'trial_days' => 14,
            'max_team_members' => 5,
            'max_campaigns' => 5,
            'max_integrations' => 5,
            'allowed_integrations' => ['shopify', 'woocommerce'],
            'own_crm_access' => true,
            'max_channels' => 3,
            'max_automations' => 5,
            'flow_credits' => 50,
            'monthly_ai_tokens' => 50000,
            'max_ecommerce_stores' => 1,
            'max_ecommerce_products' => 2,
            'monthly_ecommerce_orders' => 2,
            'has_abandoned_cart_recovery' => false,
            'has_whatsapp_checkout' => false,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Commerce',
            'plan_id' => $this->plan->id,
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'Merchant',
            'email' => 'alice@acme.test',
            'password' => bcrypt('password123'),
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    /**
     * 1. Test store connection limit enforcement.
     */
    public function test_store_connection_limit_blocks_when_cap_reached(): void
    {
        $this->actingAs($this->user);

        // First store connection should succeed
        $response = $this->postJson('/api/ecommerce/stores', [
            'platform' => 'shopify',
            'store_url' => 'first-shop.myshopify.com',
            'credentials' => ['access_token' => 'shpat_test123'],
        ]);
        $response->assertStatus(200);
        $this->assertDatabaseHas('ecommerce_connections', [
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'first-shop.myshopify.com',
        ]);

        // Second store connection should be blocked with 403 MAX_ECOMMERCE_STORES_LIMIT_REACHED
        $response2 = $this->postJson('/api/ecommerce/stores', [
            'platform' => 'woocommerce',
            'store_url' => 'https://second-shop.com',
            'credentials' => ['consumer_key' => 'ck_123', 'consumer_secret' => 'cs_123'],
        ]);
        $response2->assertStatus(403);
        $response2->assertJson([
            'error_code' => 'MAX_ECOMMERCE_STORES_LIMIT_REACHED',
        ]);

        // OAuth endpoint should also block
        $oauthResp = $this->postJson('/api/ecommerce/oauth/woocommerce/authorize', [
            'store_url' => 'https://second-shop.com',
        ]);
        $oauthResp->assertStatus(403);
        $oauthResp->assertJson([
            'error_code' => 'MAX_ECOMMERCE_STORES_LIMIT_REACHED',
        ]);

        // Upgrading plan to allow 2 stores enables connection
        $this->plan->update(['max_ecommerce_stores' => 2]);

        $response3 = $this->postJson('/api/ecommerce/stores', [
            'platform' => 'woocommerce',
            'store_url' => 'https://second-shop.com',
            'credentials' => ['consumer_key' => 'ck_123', 'consumer_secret' => 'cs_123'],
        ]);
        $response3->assertStatus(200);
    }

    /**
     * 2. Test product creation limit enforcement.
     */
    public function test_product_creation_limit_blocks_when_cap_reached(): void
    {
        $this->actingAs($this->user);

        // Product 1 - Allowed
        $res1 = $this->postJson('/api/ecommerce/products', [
            'title' => 'Product One',
            'price' => 29.99,
            'stock_quantity' => 10,
        ]);
        $res1->assertStatus(201);

        // Product 2 - Allowed (limit is 2)
        $res2 = $this->postJson('/api/ecommerce/products', [
            'title' => 'Product Two',
            'price' => 49.99,
            'stock_quantity' => 5,
        ]);
        $res2->assertStatus(201);

        // Product 3 - Blocked by cap
        $res3 = $this->postJson('/api/ecommerce/products', [
            'title' => 'Product Three',
            'price' => 99.99,
            'stock_quantity' => 2,
        ]);
        $res3->assertStatus(403);
        $res3->assertJson([
            'error_code' => 'MAX_ECOMMERCE_PRODUCTS_LIMIT_REACHED',
        ]);

        // syncProducts check returns 403 when at or over capacity
        $syncRes = $this->postJson('/api/ecommerce/products/sync');
        $syncRes->assertStatus(403);
        $syncRes->assertJson([
            'error_code' => 'MAX_ECOMMERCE_PRODUCTS_LIMIT_REACHED',
        ]);
    }

    /**
     * 3. Test catalog sync job stops inserting new items when product cap is reached.
     */
    public function test_catalog_sync_stops_inserting_when_product_cap_reached(): void
    {
        $connection = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'test-store.myshopify.com',
            'credentials' => [],
            'status' => 'active',
            'webhook_secret' => 'whsec_test',
        ]);

        // Plan has max_ecommerce_products = 2
        // SyncEcommerceCatalogJob mock products list has 5 products.
        // It should only insert up to 2 products!
        $mockEmbeddingService = $this->createMock(EmbeddingService::class);
        $mockEmbeddingService->method('getEmbedding')->willReturn(array_fill(0, 768, 0.01));

        $job = new SyncEcommerceCatalogJob($connection->id);
        $job->handle($mockEmbeddingService);

        $insertedCount = EcommerceProduct::where('tenant_id', $this->tenant->id)->count();
        $this->assertEquals(2, $insertedCount, 'SyncEcommerceCatalogJob should not exceed max_ecommerce_products plan cap.');
    }

    /**
     * 4. Test monthly order limits and webhook warning flag.
     */
    public function test_monthly_order_limit_warning_and_sync_cap(): void
    {
        $connection = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'test-orders.myshopify.com',
            'credentials' => [],
            'status' => 'active',
            'webhook_secret' => 'whsec_orders_test_123',
        ]);

        $payloadOrder1 = [
            'id' => '1001',
            'order_number' => '#1001',
            'email' => 'buyer1@example.com',
            'total_price' => '35.00',
            'line_items' => [],
        ];
        $hmac1 = base64_encode(hash_hmac('sha256', json_encode($payloadOrder1), $connection->webhook_secret, true));

        // Order 1 (within limit of 2)
        $res1 = $this->withHeaders([
            'X-Shopify-Shop-Domain' => 'test-orders.myshopify.com',
            'X-Shopify-Hmac-SHA256' => $hmac1,
            'X-Shopify-Topic' => 'orders/create',
        ])->postJson('/api/webhooks/ecommerce/shopify', $payloadOrder1);

        $res1->assertStatus(200);
        $res1->assertJson(['status' => 'processed', 'over_limit' => false]);

        // Order 2 (hits cap of 2)
        $payloadOrder2 = [
            'id' => '1002',
            'order_number' => '#1002',
            'email' => 'buyer2@example.com',
            'total_price' => '45.00',
            'line_items' => [],
        ];
        $hmac2 = base64_encode(hash_hmac('sha256', json_encode($payloadOrder2), $connection->webhook_secret, true));

        $res2 = $this->withHeaders([
            'X-Shopify-Shop-Domain' => 'test-orders.myshopify.com',
            'X-Shopify-Hmac-SHA256' => $hmac2,
            'X-Shopify-Topic' => 'orders/create',
        ])->postJson('/api/webhooks/ecommerce/shopify', $payloadOrder2);

        $res2->assertStatus(200);

        // Order 3 (exceeds cap) -> still persisted for bookkeeping, but over_limit is true
        $payloadOrder3 = [
            'id' => '1003',
            'order_number' => '#1003',
            'email' => 'buyer3@example.com',
            'total_price' => '99.00',
            'line_items' => [],
        ];
        $hmac3 = base64_encode(hash_hmac('sha256', json_encode($payloadOrder3), $connection->webhook_secret, true));

        $res3 = $this->withHeaders([
            'X-Shopify-Shop-Domain' => 'test-orders.myshopify.com',
            'X-Shopify-Hmac-SHA256' => $hmac3,
            'X-Shopify-Topic' => 'orders/create',
        ])->postJson('/api/webhooks/ecommerce/shopify', $payloadOrder3);

        $res3->assertStatus(200);
        $res3->assertJson([
            'status' => 'processed',
            'over_limit' => true,
        ]);
        $this->assertNotNull($res3->json('limit_warning'));
    }

    /**
     * 5. Test abandoned cart recovery gating.
     */
    public function test_abandoned_cart_recovery_gated_by_plan(): void
    {
        $this->actingAs($this->user);

        $cart = EcommerceAbandonedCart::create([
            'tenant_id' => $this->tenant->id,
            'cart_token' => 'cart_abc_123',
            'checkout_url' => 'https://myshop.com/checkout/123',
            'total_price' => 59.90,
            'items_summary' => [],
            'recovery_status' => 'pending',
        ]);

        // Attempt manual recovery trigger when has_abandoned_cart_recovery is false
        $res = $this->postJson("/api/ecommerce/abandoned-carts/{$cart->id}/trigger");
        $res->assertStatus(403);
        $res->assertJson([
            'error_code' => 'ABANDONED_CART_RECOVERY_NOT_IN_PLAN',
        ]);

        // Incoming checkout webhook sets recovery_status to 'plan_restricted' when feature is disabled
        $connection = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'cart-test.myshopify.com',
            'credentials' => [],
            'status' => 'active',
            'webhook_secret' => 'whsec_cart_123',
        ]);

        $checkoutPayload = [
            'token' => 'chk_token_999',
            'email' => 'abandoned@test.com',
            'total_price' => '85.00',
            'line_items' => [],
        ];
        $hmac = base64_encode(hash_hmac('sha256', json_encode($checkoutPayload), $connection->webhook_secret, true));

        $webhookRes = $this->withHeaders([
            'X-Shopify-Shop-Domain' => 'cart-test.myshopify.com',
            'X-Shopify-Hmac-SHA256' => $hmac,
            'X-Shopify-Topic' => 'checkouts/create',
        ])->postJson('/api/webhooks/ecommerce/shopify', $checkoutPayload);

        $webhookRes->assertStatus(200);
        $savedCart = EcommerceAbandonedCart::where('cart_token', 'chk_token_999')->first();
        $this->assertEquals('plan_restricted', $savedCart->recovery_status);

        // Now upgrade plan to enable cart recovery
        $this->plan->update(['has_abandoned_cart_recovery' => true]);

        $allowedRes = $this->postJson("/api/ecommerce/abandoned-carts/{$cart->id}/trigger");
        $allowedRes->assertStatus(200);
    }

    /**
     * 6. Test WhatsApp catalog checkout gating.
     */
    public function test_whatsapp_catalog_checkout_gated_by_plan(): void
    {
        $this->actingAs($this->user);

        // When has_whatsapp_checkout is false, sendInteractive is rejected with 403
        $res = $this->postJson('/api/ecommerce/whatsapp-catalog/send-interactive', [
            'recipient_phone' => '15551234567',
            'message_type' => 'catalog_message',
            'body' => 'Check out our goods',
        ]);

        $res->assertStatus(403);
        $res->assertJson([
            'error_code' => 'WHATSAPP_CHECKOUT_NOT_IN_PLAN',
        ]);

        // syncCatalog also checks has_whatsapp_checkout
        $syncRes = $this->postJson('/api/ecommerce/whatsapp-catalog/sync');
        $syncRes->assertStatus(403);
        $syncRes->assertJson([
            'error_code' => 'WHATSAPP_CHECKOUT_NOT_IN_PLAN',
        ]);

        // Upgrade plan to enable whatsapp checkout
        $this->plan->update(['has_whatsapp_checkout' => true]);

        // Now syncCatalog should succeed
        $syncAllowed = $this->postJson('/api/ecommerce/whatsapp-catalog/sync');
        $syncAllowed->assertStatus(200);
        $syncAllowed->assertJson(['success' => true]);
    }

    /**
     * 7. Test Billing subscription endpoint exposes ecommerce limits and usage.
     */
    public function test_billing_subscription_exposes_ecommerce_limits(): void
    {
        $this->actingAs($this->user);

        $res = $this->getJson('/api/billing/subscription');
        $res->assertStatus(200);
        $res->assertJsonStructure([
            'plan' => [
                'max_ecommerce_stores',
                'max_ecommerce_products',
                'monthly_ecommerce_orders',
                'has_abandoned_cart_recovery',
                'has_whatsapp_checkout',
            ],
            'ecommerce_limits' => [
                'stores' => ['limit', 'used', 'is_unlimited'],
                'products' => ['limit', 'used', 'is_unlimited'],
                'monthly_orders' => ['limit', 'used', 'is_unlimited'],
                'has_abandoned_cart_recovery',
                'has_whatsapp_checkout',
            ],
        ]);

        $this->assertEquals(1, $res->json('ecommerce_limits.stores.limit'));
        $this->assertEquals(2, $res->json('ecommerce_limits.products.limit'));
        $this->assertEquals(2, $res->json('ecommerce_limits.monthly_orders.limit'));
        $this->assertFalse($res->json('ecommerce_limits.has_abandoned_cart_recovery'));
        $this->assertFalse($res->json('ecommerce_limits.has_whatsapp_checkout'));
    }
}
