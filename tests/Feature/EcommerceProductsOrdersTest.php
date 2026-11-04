<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\EcommerceAbandonedCart;
use App\Models\EcommerceConnection;
use App\Models\EcommerceOrder;
use App\Models\EcommerceProduct;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Jobs\SyncEcommerceCatalogJob;
use App\Services\AiEcommerceToolService;
use App\Services\EmbeddingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class EcommerceProductsOrdersTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;
    private EcommerceConnection $shopifyConn;
    private EcommerceConnection $wooConn;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.shopify.api_version', '2025-01');

        $this->tenant = Tenant::create([
            'company_name' => 'Products Orders Tenant',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Commerce',
            'last_name' => 'Manager',
            'email' => 'manager@teststore.com',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        $this->shopifyConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'products-test-store.myshopify.com',
            'credentials' => ['access_token' => 'shpat_test_access_token_abc'],
            'status' => 'active',
            'webhook_secret' => 'whsec_test_secret',
        ]);

        $this->wooConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'woocommerce',
            'store_url' => 'https://test-woo-shop.com',
            'credentials' => [
                'consumer_key' => 'ck_test_key_123',
                'consumer_secret' => 'cs_test_secret_456',
            ],
            'status' => 'active',
            'webhook_secret' => 'whsec_woo_secret',
        ]);
    }

    /**
     * 1. Test listing products with search, pagination, and stock filters.
     */
    public function test_list_products_with_pagination_search_and_filters()
    {
        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_product_id' => '1001',
            'title' => 'Ergonomic Desk Chair',
            'handle' => 'ergonomic-desk-chair',
            'price' => 299.99,
            'sku' => 'CHAIR-ERG-01',
            'stock_quantity' => 15,
            'status' => 'active',
            'description' => 'High quality mesh chair with lumbar support',
        ]);

        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_product_id' => '1002',
            'title' => 'Standing Desk Converter',
            'handle' => 'standing-desk-converter',
            'price' => 189.50,
            'sku' => 'DESK-CONV-02',
            'stock_quantity' => 0,
            'status' => 'out_of_stock',
            'description' => 'Adjustable height riser for desktop',
        ]);

        // List all
        $res = $this->actingAs($this->user)->getJson('/api/ecommerce/products');
        $res->assertStatus(200);
        $res->assertJsonStructure([
            'products' => ['data', 'total', 'current_page'],
            'metrics' => ['total_products', 'in_stock', 'out_of_stock', 'total_stores'],
        ]);
        $this->assertEquals(2, $res->json('metrics.total_products'));
        $this->assertEquals(1, $res->json('metrics.in_stock'));
        $this->assertEquals(1, $res->json('metrics.out_of_stock'));

        // Search by keyword
        $searchRes = $this->actingAs($this->user)->getJson('/api/ecommerce/products?search=Chair');
        $searchRes->assertStatus(200);
        $this->assertCount(1, $searchRes->json('products.data'));
        $this->assertEquals('Ergonomic Desk Chair', $searchRes->json('products.data.0.title'));

        // Filter by out_of_stock status
        $filterRes = $this->actingAs($this->user)->getJson('/api/ecommerce/products?status=out_of_stock');
        $filterRes->assertStatus(200);
        $this->assertCount(1, $filterRes->json('products.data'));
        $this->assertEquals('Standing Desk Converter', $filterRes->json('products.data.0.title'));
    }

    /**
     * 2. Test manual product creation pushes to Shopify API.
     */
    public function test_create_product_local_and_shopify_push()
    {
        $apiVersion = config('services.shopify.api_version', '2025-01');
        Http::fake([
            "https://products-test-store.myshopify.com/admin/api/{$apiVersion}/products.json" => Http::response([
                'product' => [
                    'id' => 99887766,
                    'title' => 'Wireless Keyboard Pro',
                ]
            ], 201),
        ]);

        $payload = [
            'title' => 'Wireless Keyboard Pro',
            'price' => 89.99,
            'sku' => 'KEY-PRO-01',
            'stock_quantity' => 25,
            'description' => 'Mechanical wireless keyboard with RGB lighting',
            'image_url' => 'https://example.com/keyboard.jpg',
        ];

        $res = $this->actingAs($this->user)->postJson('/api/ecommerce/products', $payload);
        $res->assertStatus(201);
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('product.title', 'Wireless Keyboard Pro');
        $res->assertJsonPath('product.external_product_id', '99887766');

        $this->assertDatabaseHas('ecommerce_products', [
            'tenant_id' => $this->tenant->id,
            'title' => 'Wireless Keyboard Pro',
            'external_product_id' => '99887766',
            'stock_quantity' => 25,
            'status' => 'active',
        ]);
    }

    /**
     * 3. Test update product with two-way store synchronization.
     */
    public function test_update_product_and_store_two_way_sync()
    {
        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_product_id' => '778899',
            'title' => 'Original Monitor Stand',
            'handle' => 'original-monitor-stand',
            'price' => 45.00,
            'sku' => 'STAND-01',
            'stock_quantity' => 10,
            'status' => 'active',
        ]);

        $apiVersion = config('services.shopify.api_version', '2025-01');
        $shopifyUpdated = false;

        Http::fake([
            "https://products-test-store.myshopify.com/admin/api/{$apiVersion}/products/778899.json" => function ($request) use (&$shopifyUpdated) {
                $shopifyUpdated = true;
                $body = json_decode($request->body(), true);
                $this->assertEquals('Updated Monitor Stand Deluxe', $body['product']['title']);
                $this->assertEquals('59.99', $body['product']['variants'][0]['price']);
                return Http::response(['product' => ['id' => 778899]], 200);
            },
        ]);

        $res = $this->actingAs($this->user)->putJson("/api/ecommerce/products/{$product->id}", [
            'title' => 'Updated Monitor Stand Deluxe',
            'price' => 59.99,
            'stock_quantity' => 0, // Should auto switch status to out_of_stock
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('product.title', 'Updated Monitor Stand Deluxe');
        $res->assertJsonPath('product.status', 'out_of_stock');

        $this->assertTrue($shopifyUpdated);

        $product->refresh();
        $this->assertEquals('Updated Monitor Stand Deluxe', $product->title);
        $this->assertEquals(59.99, (float) $product->price);
        $this->assertEquals(0, $product->stock_quantity);
        $this->assertEquals('out_of_stock', $product->status);
    }

    /**
     * 4. Test delete product removes from DB and triggers external store delete.
     */
    public function test_delete_product_removes_from_db_and_calls_external_store()
    {
        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_product_id' => '554433',
            'title' => 'Product To Be Deleted',
            'price' => 19.99,
            'stock_quantity' => 5,
            'status' => 'active',
        ]);

        $apiVersion = config('services.shopify.api_version', '2025-01');
        $deletedFromShopify = false;

        Http::fake([
            "https://products-test-store.myshopify.com/admin/api/{$apiVersion}/products/554433.json" => function ($request) use (&$deletedFromShopify) {
                $deletedFromShopify = true;
                return Http::response([], 200);
            },
        ]);

        $res = $this->actingAs($this->user)->deleteJson("/api/ecommerce/products/{$product->id}");
        $res->assertStatus(200);
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('message', 'Product removed successfully.');

        $this->assertTrue($deletedFromShopify);
        $this->assertSoftDeleted('ecommerce_products', ['id' => $product->id]);
        $this->assertNull(EcommerceProduct::find($product->id));
    }

    /**
     * 5. Test catalog sync job ingests products and generates AI embeddings.
     */
    public function test_catalog_product_sync_job_ingests_and_vectorizes()
    {
        $apiVersion = config('services.shopify.api_version', '2025-01');

        Http::fake([
            "https://products-test-store.myshopify.com/admin/api/{$apiVersion}/products.json?limit=50" => Http::response([
                'products' => [
                    [
                        'id' => 911001,
                        'title' => 'Noise Cancelling Headset',
                        'handle' => 'noise-cancelling-headset',
                        'body_html' => '<p>Crystal clear audio</p>',
                        'product_type' => 'Audio',
                        'tags' => 'Wireless,Bluetooth',
                        'variants' => [
                            [
                                'id' => 11,
                                'price' => '129.99',
                                'inventory_quantity' => 18,
                                'sku' => 'NCH-001',
                            ]
                        ],
                        'images' => [
                            ['src' => 'https://products-test-store.myshopify.com/headset.jpg']
                        ]
                    ]
                ]
            ], 200),
            "https://products-test-store.myshopify.com/admin/api/{$apiVersion}/orders.json*" => Http::response([
                'orders' => []
            ], 200),
        ]);

        $mockEmbedding = array_fill(0, 1536, 0.05);
        $embeddingService = $this->createMock(EmbeddingService::class);
        $embeddingService->expects($this->once())
            ->method('getEmbedding')
            ->willReturn($mockEmbedding);

        $job = new SyncEcommerceCatalogJob($this->shopifyConn->id);
        $job->handle($embeddingService);

        $this->assertDatabaseHas('ecommerce_products', [
            'tenant_id' => $this->tenant->id,
            'external_product_id' => '911001',
            'title' => 'Noise Cancelling Headset',
            'price' => 129.99,
            'stock_quantity' => 18,
            'sku' => 'NCH-001',
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('knowledge_sources', [
            'source_type' => 'ecommerce_catalog',
            'status' => 'indexed',
        ]);

        $this->assertDatabaseHas('knowledge_chunks', [
            'chunk_index' => 0,
        ]);
    }

    /**
     * 6. Test listing orders with metrics, pagination, and status filters.
     */
    public function test_list_orders_with_metrics_and_search_filters()
    {
        EcommerceOrder::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_order_id' => 'ord_1001',
            'order_number' => '#1001',
            'customer_name' => 'Alice Johnson',
            'customer_email' => 'alice@example.com',
            'customer_phone' => '+15551234567',
            'total_price' => 150.00,
            'subtotal_price' => 140.00,
            'financial_status' => 'paid',
            'fulfillment_status' => 'fulfilled',
            'status' => 'open',
            'tracking_number' => 'TRACK-123456',
            'items_count' => 2,
            'items_summary' => [
                ['title' => 'Desk Mat', 'quantity' => 1, 'price' => 50.00],
                ['title' => 'Lamp', 'quantity' => 1, 'price' => 100.00],
            ],
            'external_created_at' => now(),
        ]);

        EcommerceOrder::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_order_id' => 'ord_1002',
            'order_number' => '#1002',
            'customer_name' => 'Bob Williams',
            'customer_email' => 'bob@example.com',
            'customer_phone' => '+15559876543',
            'total_price' => 75.50,
            'subtotal_price' => 70.00,
            'financial_status' => 'pending',
            'fulfillment_status' => 'unfulfilled',
            'status' => 'open',
            'items_count' => 1,
            'items_summary' => [
                ['title' => 'Mousepad', 'quantity' => 1, 'price' => 75.50],
            ],
            'external_created_at' => now()->subDay(),
        ]);

        // List all orders
        $res = $this->actingAs($this->user)->getJson('/api/ecommerce/orders');
        $res->assertStatus(200);
        $res->assertJsonStructure([
            'success',
            'orders' => ['data', 'total', 'current_page'],
            'metrics' => ['total_orders', 'paid_orders', 'pending_orders', 'fulfilled_orders', 'total_revenue'],
        ]);

        $this->assertEquals(2, $res->json('metrics.total_orders'));
        $this->assertEquals(1, $res->json('metrics.paid_orders'));
        $this->assertEquals(1, $res->json('metrics.pending_orders'));
        $this->assertEquals(1, $res->json('metrics.fulfilled_orders'));
        $this->assertEquals(150.00, (float) $res->json('metrics.total_revenue'));

        // Search by order number
        $searchRes = $this->actingAs($this->user)->getJson('/api/ecommerce/orders?search=1001');
        $searchRes->assertStatus(200);
        $this->assertCount(1, $searchRes->json('orders.data'));
        $this->assertEquals('#1001', $searchRes->json('orders.data.0.order_number'));

        // Filter by financial status
        $filterRes = $this->actingAs($this->user)->getJson('/api/ecommerce/orders?financial_status=pending');
        $filterRes->assertStatus(200);
        $this->assertCount(1, $filterRes->json('orders.data'));
        $this->assertEquals('#1002', $filterRes->json('orders.data.0.order_number'));
    }

    /**
     * 7. Test show and delete single order.
     */
    public function test_show_and_delete_order()
    {
        $order = EcommerceOrder::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_order_id' => 'ord_9999',
            'order_number' => '#9999',
            'customer_name' => 'Charlie Brown',
            'customer_email' => 'charlie@example.com',
            'total_price' => 49.99,
            'financial_status' => 'paid',
            'fulfillment_status' => 'unfulfilled',
            'status' => 'open',
            'items_count' => 1,
            'items_summary' => [
                ['title' => 'Coffee Mug', 'quantity' => 1, 'price' => 49.99],
            ],
            'external_created_at' => now(),
        ]);

        // Show single order
        $showRes = $this->actingAs($this->user)->getJson("/api/ecommerce/orders/{$order->id}");
        $showRes->assertStatus(200);
        $showRes->assertJsonPath('success', true);
        $showRes->assertJsonPath('order.order_number', '#9999');

        // Delete order
        $delRes = $this->actingAs($this->user)->deleteJson("/api/ecommerce/orders/{$order->id}");
        $delRes->assertStatus(200);
        $delRes->assertJsonPath('success', true);
        $this->assertSoftDeleted('ecommerce_orders', ['id' => $order->id]);
        $this->assertNull(EcommerceOrder::find($order->id));
    }

    /**
     * 8. Test syncOrdersForConnection links CRM contact automatically.
     */
    public function test_sync_orders_shopify_links_crm_contact()
    {
        // Pre-create matching contact in CRM
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Samantha',
            'last_name' => 'Ray',
            'email' => 'samantha@example.com',
            'phone' => '+14155551234',
        ]);

        $apiVersion = config('services.shopify.api_version', '2025-01');
        Http::fake([
            "https://products-test-store.myshopify.com/admin/api/{$apiVersion}/orders.json?status=any&limit=50" => Http::response([
                'orders' => [
                    [
                        'id' => 881122,
                        'name' => '#881122',
                        'total_price' => '320.00',
                        'subtotal_price' => '300.00',
                        'total_tax' => '20.00',
                        'currency' => 'USD',
                        'financial_status' => 'paid',
                        'fulfillment_status' => 'fulfilled',
                        'email' => 'samantha@example.com',
                        'customer' => [
                            'first_name' => 'Samantha',
                            'last_name' => 'Ray',
                            'email' => 'samantha@example.com',
                            'phone' => '+14155551234',
                        ],
                        'line_items' => [
                            [
                                'id' => 1,
                                'product_id' => 911001,
                                'title' => 'Noise Cancelling Headset',
                                'quantity' => 2,
                                'price' => '150.00',
                            ]
                        ],
                        'fulfillments' => [
                            [
                                'tracking_number' => 'FEDEX-998877',
                                'tracking_url' => 'https://fedex.com/track/FEDEX-998877',
                            ]
                        ]
                    ]
                ]
            ], 200),
        ]);

        $controller = new \App\Http\Controllers\Integrations\EcommerceIntegrationController();
        $synced = $controller->syncOrdersForConnection($this->shopifyConn);

        $this->assertEquals(1, $synced);

        $order = EcommerceOrder::where('tenant_id', $this->tenant->id)
            ->where('external_order_id', '881122')
            ->first();

        $this->assertNotNull($order);
        $this->assertEquals($contact->id, $order->contact_id);
        $this->assertEquals('Samantha Ray', $order->customer_name);
        $this->assertEquals('samantha@example.com', $order->customer_email);
        $this->assertEquals('FEDEX-998877', $order->tracking_number);
    }

    /**
     * 9. Test customerContext in Shared Inbox resolves contact orders and cart.
     */
    public function test_customer_context_in_shared_inbox()
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Diana',
            'last_name' => 'Prince',
            'email' => 'diana@themyscira.com',
            'phone' => '+18005559999',
        ]);

        EcommerceAbandonedCart::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'contact_id' => $contact->id,
            'cart_token' => 'token_diana_01',
            'customer_email' => 'diana@themyscira.com',
            'total_price' => 120.00,
            'checkout_url' => 'https://products-test-store.myshopify.com/checkouts/diana',
            'recovery_status' => 'pending',
            'items_summary' => [
                ['title' => 'Golden Lasso', 'price' => 120.00, 'quantity' => 1]
            ],
        ]);

        EcommerceOrder::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'contact_id' => $contact->id,
            'external_order_id' => 'ord_diana_01',
            'order_number' => '#DIANA-101',
            'customer_name' => 'Diana Prince',
            'customer_email' => 'diana@themyscira.com',
            'customer_phone' => '+18005559999',
            'total_price' => 250.00,
            'financial_status' => 'paid',
            'fulfillment_status' => 'fulfilled',
            'status' => 'open',
            'items_count' => 1,
            'items_summary' => [
                ['title' => 'Armor Plate', 'quantity' => 1, 'price' => 250.00],
            ],
            'external_created_at' => now(),
        ]);

        $res = $this->actingAs($this->user)->getJson(
            '/api/integrations/ecommerce/customer-context?email=' . urlencode('diana@themyscira.com') . '&phone=' . urlencode('+18005559999')
        );

        $res->assertStatus(200);
        $res->assertJsonPath('has_integration', true);
        $this->assertNotNull($res->json('active_cart'));
        $this->assertEquals('token_diana_01', $res->json('active_cart.cart_token'));
        $this->assertCount(1, $res->json('orders'));
        $this->assertEquals('#DIANA-101', $res->json('orders.0.order_number'));
    }

    /**
     * 10. Test AI E-Commerce tool execution for search_products and track_order_status.
     */
    public function test_ai_tools_search_products_and_order_tracking()
    {
        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_product_id' => 'ai_prod_1',
            'title' => 'Ultra Slim Bluetooth Speaker',
            'handle' => 'ultra-slim-bluetooth-speaker',
            'price' => 49.99,
            'sku' => 'SPK-BLU-01',
            'stock_quantity' => 22,
            'status' => 'active',
            'description' => 'Waterproof outdoor speaker with rich bass',
        ]);

        EcommerceOrder::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_order_id' => 'ord_ai_track',
            'order_number' => '#AI-5005',
            'customer_name' => 'Bruce Wayne',
            'customer_email' => 'bruce@waynecorp.com',
            'customer_phone' => '+19998887777',
            'total_price' => 49.99,
            'financial_status' => 'paid',
            'fulfillment_status' => 'fulfilled',
            'status' => 'open',
            'tracking_number' => 'UPS-WAYNE-99',
            'tracking_url' => 'https://ups.com/track/UPS-WAYNE-99',
            'items_count' => 1,
            'items_summary' => [
                ['title' => 'Gadget Bat', 'quantity' => 1, 'price' => 49.99],
            ],
            'external_created_at' => now(),
        ]);

        $aiService = new AiEcommerceToolService();

        // 1. search_products tool
        $searchResult = json_decode($aiService->executeTool(
            'search_products',
            ['query' => 'Speaker'],
            $this->tenant->id,
            $this->shopifyConn->id
        ), true);

        $this->assertTrue($searchResult['success']);
        $this->assertGreaterThanOrEqual(1, $searchResult['count']);
        $this->assertEquals('Ultra Slim Bluetooth Speaker', $searchResult['products'][0]['title']);

        // 2. track_order_status tool
        $trackingResult = json_decode($aiService->executeTool(
            'track_order_status',
            ['order_number' => '#AI-5005'],
            $this->tenant->id,
            $this->shopifyConn->id
        ), true);

        $this->assertTrue($trackingResult['success']);
        $this->assertEquals('#AI-5005', $trackingResult['order']['order_number']);
        $this->assertEquals('UPS-WAYNE-99', $trackingResult['order']['tracking_number']);
        $this->assertEquals('fulfilled', $trackingResult['order']['fulfillment_status']);
    }

    /**
     * 11. Test WooCommerce product creation & update push with query param auth fallback.
     */
    public function test_create_and_update_product_woocommerce_push()
    {
        // Deactivate shopify connection so wooConn is the primary active one
        $this->shopifyConn->update(['status' => 'inactive']);

        $wooCreated = false;
        $wooUpdated = false;

        Http::fake([
            'https://test-woo-shop.com/wp-json/wc/v3/products*' => function ($request) use (&$wooCreated, &$wooUpdated) {
                if ($request->method() === 'POST') {
                    $wooCreated = true;
                    return Http::response(['id' => 771122], 201);
                }
                if ($request->method() === 'PUT') {
                    if (!str_contains($request->url(), 'consumer_key=')) {
                        return Http::response(['message' => 'Unauthorized header stripped'], 401);
                    }
                    $wooUpdated = true;
                    return Http::response(['id' => 771122], 200);
                }
                return Http::response([], 200);
            },
        ]);

        // 1. Create product pushing to WooCommerce
        $createRes = $this->actingAs($this->user)->postJson('/api/ecommerce/products', [
            'title' => 'Woo Luxury Desk Mat',
            'price' => 39.99,
            'stock_quantity' => 10,
        ]);

        $createRes->assertStatus(201);
        $productId = $createRes->json('product.id');
        $this->assertEquals('771122', $createRes->json('product.external_product_id'));
        $this->assertTrue($wooCreated);

        // 2. Update product pushing to WooCommerce with 401 fallback
        $updateRes = $this->actingAs($this->user)->putJson("/api/ecommerce/products/{$productId}", [
            'price' => 49.99,
            'stock_quantity' => 8,
        ]);

        $updateRes->assertStatus(200);
        $updateRes->assertJsonPath('success', true);
        $this->assertTrue($wooUpdated);
    }

    /**
     * 12. Test webhook order creation links contact and populates customer_name.
     */
    public function test_webhook_order_creation_links_contact_and_populates_customer_name()
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Oliver',
            'last_name' => 'Queen',
            'email' => 'oliver@starlingcity.com',
            'phone' => '+15557778888',
        ]);

        $cart = EcommerceAbandonedCart::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'contact_id' => $contact->id,
            'cart_token' => 'cart_starling_01',
            'checkout_url' => 'https://products-test-store.myshopify.com/checkouts/starling',
            'customer_email' => 'oliver@starlingcity.com',
            'total_price' => 180.00,
            'recovery_status' => 'pending',
            'items_summary' => [['title' => 'Compound Bow', 'price' => 180.00, 'quantity' => 1]],
        ]);

        $orderPayload = [
            'id' => 44332211,
            'name' => '#44332211',
            'cart_token' => 'cart_starling_01',
            'total_price' => '180.00',
            'financial_status' => 'paid',
            'fulfillment_status' => 'unfulfilled',
            'email' => 'oliver@starlingcity.com',
            'customer' => [
                'first_name' => 'Oliver',
                'last_name' => 'Queen',
                'email' => 'oliver@starlingcity.com',
                'phone' => '+15557778888',
            ],
            'line_items' => [
                ['id' => 1, 'title' => 'Compound Bow', 'quantity' => 1, 'price' => '180.00']
            ],
        ];

        $rawBody = json_encode($orderPayload);
        $hmac = base64_encode(hash_hmac('sha256', $rawBody, $this->shopifyConn->webhook_secret, true));

        $res = $this->withHeaders([
            'X-Shopify-Shop-Domain' => 'products-test-store.myshopify.com',
            'X-Shopify-Hmac-SHA256' => $hmac,
            'X-Shopify-Topic' => 'orders/create',
        ])->postJson('/api/webhooks/ecommerce/shopify', $orderPayload);

        $res->assertStatus(200);
        $res->assertJsonPath('status', 'processed');

        $this->assertDatabaseHas('ecommerce_orders', [
            'tenant_id' => $this->tenant->id,
            'external_order_id' => '44332211',
            'contact_id' => $contact->id,
            'customer_name' => 'Oliver Queen',
            'customer_email' => 'oliver@starlingcity.com',
            'total_price' => 180.00,
        ]);

        // Cart should be marked recovered
        $cart->refresh();
        $this->assertEquals('recovered', $cart->recovery_status);
        $this->assertNotNull($cart->recovered_at);
    }

    /**
     * 13. Test plan limits prevent exceeding ecommerce products quota.
     */
    public function test_plan_limits_prevent_unauthorized_product_creation()
    {
        // Set tenant plan limit to 1 product
        $plan = Plan::create([
            'name' => 'Starter Plan',
            'slug' => 'starter',
            'price' => 19,
            'max_ecommerce_products' => 1,
            'features' => [
                'ecommerce_products_limit' => 1,
            ],
            'status' => 'active',
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        // 1. Create first product - allowed
        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->shopifyConn->id,
            'external_product_id' => 'first_prod',
            'title' => 'First Product Allowed',
            'price' => 10.00,
            'stock_quantity' => 1,
            'status' => 'active',
        ]);

        // 2. Attempt to create second product - blocked with 403
        $res = $this->actingAs($this->user)->postJson('/api/ecommerce/products', [
            'title' => 'Second Product Exceeding Limit',
            'price' => 20.00,
        ]);

        $res->assertStatus(403);
        $res->assertJsonPath('error_code', 'MAX_ECOMMERCE_PRODUCTS_LIMIT_REACHED');
    }
}

