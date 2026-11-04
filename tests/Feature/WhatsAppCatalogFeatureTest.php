<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Tenant;
use App\Models\Plan;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Contact;
use App\Models\Message;
use App\Models\EcommerceProduct;
use App\Models\EcommerceOrder;
use App\Jobs\ProcessInboundMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

class WhatsAppCatalogFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $whatsappChannel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Meta Commerce Test Tenant',
            'status' => 'active',
        ]);

        $plan = Plan::create([
            'name' => 'Enterprise E-Commerce',
            'slug' => 'enterprise-ecommerce',
            'price' => 199,
            'max_channels' => -1,
            'allowed_channels' => [
                'whatsapp' => -1,
                'whatsapp_cloud' => -1,
            ],
            'max_automations' => -1,
            'max_campaigns' => -1,
            'flow_credits' => -1,
            'monthly_ai_tokens' => -1,
            'has_whatsapp_checkout' => true,
            'has_abandoned_cart_recovery' => true,
            'monthly_messages' => -1,
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Catalog',
            'last_name' => 'Manager',
            'email' => 'catalog.manager@example.com',
            'password' => bcrypt('password123'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->whatsappChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp_cloud',
            'name' => 'Official Storefront WhatsApp Line',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '1092837465',
                'whatsapp_business_account_id' => '9988776655',
                'waba_id' => '9988776655',
                'meta_business_account_id' => 'bm_8877665544',
                'access_token' => 'meta_test_access_token_123',
                'whatsapp_catalog_settings' => [
                    'catalog_id' => 'cat_existing_999',
                    'catalog_name' => 'Pre-existing Store Catalog',
                    'cart_enabled' => true,
                    'catalog_enabled' => true,
                    'auto_sync' => true,
                ],
            ],
        ]);
    }

    public function test_can_get_whatsapp_catalog_status(): void
    {
        Sanctum::actingAs($this->user);

        // Seed sample product
        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'external_product_id' => 'prod_101',
            'sku' => 'SKU-SHIRT-BLUE',
            'title' => 'Classic Blue Linen Shirt',
            'price' => 49.99,
            'currency' => 'USD',
            'stock_quantity' => 15,
            'image_url' => 'https://example.com/shirt.jpg',
        ]);

        $res = $this->getJson('/api/ecommerce/whatsapp-catalog');

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('catalog.catalog_id', 'cat_existing_999');
        $res->assertJsonPath('catalog.cart_enabled', true);
        $res->assertJsonPath('catalog.catalog_enabled', true);
        $res->assertJsonPath('metrics.total_products', 1);
        $res->assertJsonPath('metrics.approved_products', 1);
        $res->assertJsonPath('products.0.retailer_id', 'SKU-SHIRT-BLUE');
    }

    public function test_can_discover_pre_approved_meta_catalogs_from_meta_graph_api(): void
    {
        Sanctum::actingAs($this->user);

        Http::fake([
            'https://graph.facebook.com/v21.0/9988776655/catalogs*' => Http::response([
                'data' => [
                    [
                        'id' => 'cat_meta_111',
                        'name' => 'Official Brand Pre-Approved Catalog',
                        'vertical' => 'commerce',
                        'product_count' => 84,
                        'is_catalog_visible' => true,
                    ],
                ]
            ], 200),
            'https://graph.facebook.com/v21.0/bm_8877665544/owned_product_catalogs*' => Http::response([
                'data' => [
                    [
                        'id' => 'cat_meta_222',
                        'name' => 'Seasonal Wholesale Catalog',
                        'vertical' => 'commerce',
                        'product_count' => 32,
                    ],
                ]
            ], 200),
            'https://graph.facebook.com/v21.0/cat_existing_999*' => Http::response([
                'id' => 'cat_existing_999',
                'name' => 'Pre-existing Store Catalog',
                'vertical' => 'commerce',
                'product_count' => 12,
            ], 200),
        ]);

        $res = $this->getJson('/api/ecommerce/whatsapp-catalog/meta-catalogs');

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('waba_id', '9988776655');
        
        $catalogs = $res->json('catalogs');
        $this->assertIsArray($catalogs);
        $this->assertGreaterThanOrEqual(3, count($catalogs));

        $catalogIds = array_column($catalogs, 'id');
        $this->assertContains('cat_meta_111', $catalogIds);
        $this->assertContains('cat_meta_222', $catalogIds);
        $this->assertContains('cat_existing_999', $catalogIds);

        // Verify bound catalog is marked as currently bound
        $boundItem = collect($catalogs)->firstWhere('id', 'cat_existing_999');
        $this->assertNotNull($boundItem);
        $this->assertTrue($boundItem['is_currently_bound']);
    }

    public function test_can_update_whatsapp_catalog_settings_and_sync_with_meta(): void
    {
        Sanctum::actingAs($this->user);

        Http::fake([
            'https://graph.facebook.com/v21.0/9988776655/catalogs' => Http::response(['success' => true], 200),
            'https://graph.facebook.com/v21.0/1092837465/whatsapp_commerce_settings' => Http::response(['success' => true], 200),
        ]);

        $res = $this->postJson('/api/ecommerce/whatsapp-catalog/settings', [
            'catalog_id' => 'cat_new_333',
            'catalog_name' => 'Flagship Storefront 2026',
            'cart_enabled' => true,
            'catalog_enabled' => true,
            'auto_sync' => true,
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('catalog.catalog_id', 'cat_new_333');
        $res->assertJsonPath('catalog.catalog_name', 'Flagship Storefront 2026');

        $this->whatsappChannel->refresh();
        $creds = $this->whatsappChannel->decrypted_credentials;
        $this->assertEquals('cat_new_333', $creds['whatsapp_catalog_settings']['catalog_id']);

        // Assert Meta endpoints were notified
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '9988776655/catalogs') &&
                   $request['catalog_id'] === 'cat_new_333';
        });

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '1092837465/whatsapp_commerce_settings') &&
                   $request['is_cart_enabled'] === true &&
                   $request['is_catalog_visible'] === true;
        });
    }

    public function test_can_sync_products_from_pre_approved_meta_catalog(): void
    {
        Sanctum::actingAs($this->user);

        Http::fake([
            'https://graph.facebook.com/v21.0/cat_existing_999/products*' => Http::response([
                'data' => [
                    [
                        'id' => 'meta_prod_8001',
                        'retailer_id' => 'SKU-SHOES-BLACK',
                        'name' => 'Leather Oxford Shoes',
                        'description' => 'Premium Italian leather shoes',
                        'price' => '129.50 USD',
                        'currency' => 'USD',
                        'availability' => 'in stock',
                        'image_url' => 'https://example.com/shoes.jpg',
                        'url' => 'https://example.com/products/oxford-shoes',
                    ],
                    [
                        'id' => 'meta_prod_8002',
                        'retailer_id' => 'SKU-BELT-BROWN',
                        'name' => 'Genuine Leather Belt',
                        'description' => 'Full-grain dress belt',
                        'price' => '39.00 USD',
                        'currency' => 'USD',
                        'availability' => 'in stock',
                        'image_url' => 'https://example.com/belt.jpg',
                        'url' => 'https://example.com/products/leather-belt',
                    ]
                ]
            ], 200),
            'https://graph.facebook.com/v21.0/1092837465/whatsapp_commerce_settings' => Http::response(['success' => true], 200),
        ]);

        $res = $this->postJson('/api/ecommerce/whatsapp-catalog/sync');

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);
        $res->assertJsonPath('imported_from_meta', 2);
        $res->assertJsonPath('synced_count', 2);

        // Verify products are in database
        $shoes = EcommerceProduct::where('tenant_id', $this->tenant->id)->where('sku', 'SKU-SHOES-BLACK')->first();
        $this->assertNotNull($shoes);
        $this->assertEquals('Leather Oxford Shoes', $shoes->title);
        $this->assertEquals(129.50, (float)$shoes->price);
        $this->assertEquals(100, $shoes->stock_quantity);

        $belt = EcommerceProduct::where('tenant_id', $this->tenant->id)->where('sku', 'SKU-BELT-BROWN')->first();
        $this->assertNotNull($belt);
        $this->assertEquals('Genuine Leather Belt', $belt->title);
        $this->assertEquals(39.00, (float)$belt->price);
    }

    public function test_can_send_interactive_catalog_message_strictly_meta_compliant(): void
    {
        Sanctum::actingAs($this->user);

        Http::fake([
            'https://graph.facebook.com/v21.0/1092837465/messages' => Http::response([
                'messages' => [['id' => 'wamid.HBgLMTIzNDU2Nzg5MA==']]
            ], 200),
        ]);

        $res = $this->postJson('/api/ecommerce/whatsapp-catalog/send-interactive', [
            'recipient_phone' => '15551234567',
            'message_type' => 'catalog_message',
            'body' => 'Welcome! Check out our official WhatsApp storefront catalog.',
            'footer' => 'Free shipping on orders over $50',
            'thumbnail_product_retailer_id' => 'SKU-SHOES-BLACK',
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);

        // Inspect dispatched HTTP payload for strict Meta API v21.0 compliance
        Http::assertSent(function ($request) {
            $data = $request->data();
            if (!str_contains($request->url(), '1092837465/messages')) {
                return false;
            }

            $this->assertEquals('interactive', $data['type'] ?? null);
            $this->assertEquals('catalog_message', $data['interactive']['type'] ?? null);
            $parameters = (array)($data['interactive']['action']['parameters'] ?? []);
            $this->assertEquals('SKU-SHOES-BLACK', $parameters['thumbnail_product_retailer_id'] ?? null);
            
            // Meta strictly forbids 'header' for catalog_message
            $this->assertArrayNotHasKey('header', $data['interactive']);

            // Footer is optional but allowed (max 60 chars)
            $this->assertArrayHasKey('footer', $data['interactive']);
            $this->assertLessThanOrEqual(60, strlen($data['interactive']['footer']['text']));

            return true;
        });
    }

    public function test_can_send_interactive_single_product_message(): void
    {
        Sanctum::actingAs($this->user);

        Http::fake([
            'https://graph.facebook.com/v21.0/1092837465/messages' => Http::response([
                'messages' => [['id' => 'wamid.HBgLMTIzNDU2Nzg5MQ==']]
            ], 200),
        ]);

        $res = $this->postJson('/api/ecommerce/whatsapp-catalog/send-interactive', [
            'recipient_phone' => '15551234567',
            'message_type' => 'product',
            'product_retailer_id' => 'SKU-WATCH-GOLD',
            'body' => 'Special offer: 20% off on this luxury gold watch today!',
            'footer' => 'Limited stock available',
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);

        Http::assertSent(function ($request) {
            $data = $request->data();
            if (!str_contains($request->url(), '1092837465/messages')) {
                return false;
            }

            $this->assertEquals('interactive', $data['type'] ?? null);
            $this->assertEquals('product', $data['interactive']['type'] ?? null);
            $this->assertEquals('cat_existing_999', $data['interactive']['action']['catalog_id'] ?? null);
            $this->assertEquals('SKU-WATCH-GOLD', $data['interactive']['action']['product_retailer_id'] ?? null);

            return true;
        });
    }

    public function test_can_send_interactive_product_list_message_with_meta_limits(): void
    {
        Sanctum::actingAs($this->user);

        Http::fake([
            'https://graph.facebook.com/v21.0/1092837465/messages' => Http::response([
                'messages' => [['id' => 'wamid.HBgLMTIzNDU2Nzg5Mg==']]
            ], 200),
        ]);

        $res = $this->postJson('/api/ecommerce/whatsapp-catalog/send-interactive', [
            'recipient_phone' => '15551234567',
            'message_type' => 'product_list',
            'header' => 'Weekend Best Sellers',
            'body' => 'Handpicked items on sale this weekend only:',
            'footer' => 'Tap View Items to buy',
            'section_title' => 'Trending Footwear & Shoes Collection', // Intentionally long (> 24 chars)
            'product_retailer_ids' => [
                'SKU-ITEM-1', 'SKU-ITEM-2', 'SKU-ITEM-3'
            ],
        ]);

        $res->assertStatus(200);
        $res->assertJsonPath('success', true);

        Http::assertSent(function ($request) {
            $data = $request->data();
            if (!str_contains($request->url(), '1092837465/messages')) {
                return false;
            }

            $this->assertEquals('interactive', $data['type'] ?? null);
            $this->assertEquals('product_list', $data['interactive']['type'] ?? null);
            
            // Meta required header (max 60 chars)
            $this->assertArrayHasKey('header', $data['interactive']);
            $this->assertLessThanOrEqual(60, strlen($data['interactive']['header']['text']));

            // Meta section title must be truncated to max 24 chars
            $section = $data['interactive']['action']['sections'][0] ?? [];
            $this->assertLessThanOrEqual(24, strlen($section['title']));
            $this->assertCount(3, $section['product_items']);

            return true;
        });
    }

    public function test_inbound_whatsapp_catalog_order_webhook_creates_ecommerce_order(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'Shopper',
            'phone' => '15559876543',
            'email' => 'alice@example.com',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->whatsappChannel->id,
            'contact_id' => $contact->id,
            'external_chat_id' => '15559876543',
            'channel_type' => 'whatsapp_cloud',
            'status' => 'open',
        ]);

        // Pre-create matching product
        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'external_product_id' => 'prod_888',
            'sku' => 'SKU-HOODIE-BLACK',
            'title' => 'Signature Black Hoodie',
            'price' => 59.99,
            'currency' => 'USD',
            'stock_quantity' => 20,
        ]);

        $inboundData = [
            'direction' => 'inbound',
            'sender_identifier' => 'Alice Shopper',
            'external_chat_id' => '15559876543',
            'external_message_id' => 'wamid.ORDER_WEBHOOK_123',
            'message_type' => 'order',
            'body' => "🛒 WhatsApp Catalog Order Placed:\n• 2x SKU-HOODIE-BLACK (USD 59.99)\nTotal: USD 119.98",
            'raw_payload' => [
                'type' => 'whatsapp_catalog_order',
                'catalog_id' => 'cat_existing_999',
                'items' => [
                    [
                        'product_retailer_id' => 'SKU-HOODIE-BLACK',
                        'quantity' => 2,
                        'item_price' => 59.99,
                        'currency' => 'USD',
                    ]
                ],
                'total' => 119.98,
                'currency' => 'USD',
                'note' => 'Please leave at front door'
            ]
        ];

        // Process the inbound message job
        $job = new ProcessInboundMessageJob($this->whatsappChannel->id, $inboundData);
        $job->handle(app(\App\Services\Channels\ChannelManager::class));

        // 1. Assert EcommerceOrder was created in database
        $order = EcommerceOrder::where('tenant_id', $this->tenant->id)
            ->where('contact_id', $contact->id)
            ->first();

        $this->assertNotNull($order);
        $this->assertStringStartsWith('WA-', $order->order_number);
        $this->assertEquals('Alice Shopper', $order->customer_name);
        $this->assertEquals('15559876543', $order->customer_phone);
        $this->assertEquals(119.98, (float)$order->total_price);
        $this->assertEquals('USD', $order->currency);
        $this->assertEquals('pending', $order->financial_status);
        $this->assertEquals('unfulfilled', $order->fulfillment_status);
        $this->assertEquals('open', $order->status);
        $this->assertEquals('whatsapp_catalog', $order->metadata['source']);
        $this->assertEquals('cat_existing_999', $order->metadata['catalog_id']);
        $this->assertEquals('Please leave at front door', $order->metadata['customer_note']);

        // Check line items
        $this->assertCount(1, $order->line_items);
        $this->assertEquals('Signature Black Hoodie', $order->line_items[0]['title']);
        $this->assertEquals(2, $order->line_items[0]['quantity']);
        $this->assertEquals(59.99, (float)$order->line_items[0]['price']);

        // 2. Assert Message record was stored with order metadata
        $message = Message::where('conversation_id', $conversation->id)
            ->where('external_message_id', 'wamid.ORDER_WEBHOOK_123')
            ->first();

        $this->assertNotNull($message);
        $this->assertEquals('order', $message->message_type);
        $this->assertEquals($order->id, $message->metadata['ecommerce_order_id']);
        $this->assertEquals($order->order_number, $message->metadata['order_number']);
    }
}
