<?php

namespace Tests\Feature;

use App\Models\AiChatbot;
use App\Models\AiChatbotLog;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EcommerceAbandonedCart;
use App\Models\EcommerceConnection;
use App\Models\EcommerceOrder;
use App\Models\EcommerceProduct;
use App\Models\Message;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AiEcommerceToolService;
use App\Jobs\ProcessInboundMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AiChatbotEcommerceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Tenant $tenant;
    protected ChannelConnection $channel;
    protected EcommerceConnection $ecommerceConnection;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::create([
            'id' => 1,
            'name' => 'Pro Plan',
            'description' => 'Pro description',
            'is_active' => true,
            'trial_days' => 14,
            'max_team_members' => 10,
            'max_campaigns' => 50,
            'max_integrations' => 10,
            'own_crm_access' => true,
            'max_channels' => 10,
            'max_automations' => 20,
            'sort_order' => 1
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Omni Store Corp',
            'status' => 'active',
            'onboarding_step' => 'complete',
            'plan_id' => 1
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Sarah',
            'last_name' => 'Connor',
            'email' => 'sarah@omnistore.io',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->channel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'Main WhatsApp Store',
            'account_identifier' => '+15550001111',
            'status' => 'active',
            'credentials' => ['access_token' => 'mock_token'],
        ]);

        $this->ecommerceConnection = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'omni-demo.myshopify.com',
            'status' => 'connected',
            'credentials' => ['access_token' => 'shpat_mock_key'],
            'webhook_secret' => 'wh_secret_123',
        ]);
    }

    public function test_can_create_chatbot_with_ecommerce_configuration(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/chatbot', [
            'name' => 'E-Commerce Assistant',
            'description' => 'Handles catalog search, stock inquiry, and order tracking',
            'system_prompt' => 'You are an intelligent store assistant.',
            'status' => 'active',
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'ecommerce_settings' => [
                'enabled' => true,
                'enable_catalog_search' => true,
                'enable_stock_check' => true,
                'enable_order_tracking' => true,
                'enable_cart_recovery' => true,
                'enable_discount_generation' => true,
                'enable_instant_checkout' => true,
                'order_verification_mode' => 'phone_or_email',
                'max_discount_percent' => 15,
                'discount_code_prefix' => 'STOREAI',
            ],
            'channel_ids' => [$this->channel->id],
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('ai_chatbots', [
            'name' => 'E-Commerce Assistant',
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'status' => 'active',
        ]);

        $chatbot = AiChatbot::where('name', 'E-Commerce Assistant')->first();
        $this->assertTrue($chatbot->isEcommerceEnabled());
        $this->assertEquals(15, $chatbot->getEcommerceSetting('max_discount_percent'));
        $this->assertEquals('STOREAI', $chatbot->getEcommerceSetting('discount_code_prefix'));
    }

    public function test_ai_ecommerce_tool_service_product_search(): void
    {
        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_product_id' => 'prod_leather_01',
            'title' => 'Vintage Biker Leather Jacket',
            'handle' => 'vintage-biker-leather-jacket',
            'description' => 'Genuine top-grain leather jacket with quilted lining.',
            'price' => 199.99,
            'currency' => 'USD',
            'sku' => 'JKT-LTH-01',
            'stock_quantity' => 12,
            'status' => 'active',
            'external_url' => 'https://omni-demo.myshopify.com/products/vintage-biker-leather-jacket',
        ]);

        $toolService = app(AiEcommerceToolService::class);
        $resultJson = $toolService->executeTool(
            'search_products',
            ['query' => 'Leather Jacket'],
            $this->tenant->id,
            $this->ecommerceConnection->id
        );

        $result = json_decode($resultJson, true);
        $this->assertTrue($result['success']);
        $this->assertEquals(1, $result['count']);
        $this->assertEquals('Vintage Biker Leather Jacket', $result['products'][0]['title']);
        $this->assertStringContainsString('USD 199.99', $result['products'][0]['price']);
    }

    public function test_ai_ecommerce_tool_service_stock_check(): void
    {
        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_product_id' => 'prod_shoes_01',
            'title' => 'Running Sneakers Pro',
            'handle' => 'running-sneakers-pro',
            'description' => 'Lightweight running shoes.',
            'price' => 89.00,
            'currency' => 'USD',
            'sku' => 'SH-RUN-01',
            'stock_quantity' => 25,
            'status' => 'active',
        ]);

        $toolService = app(AiEcommerceToolService::class);
        $stockJson = $toolService->executeTool(
            'check_inventory_stock',
            ['product_id_or_sku' => 'SH-RUN-01'],
            $this->tenant->id,
            $this->ecommerceConnection->id
        );

        $stock = json_decode($stockJson, true);
        $this->assertTrue($stock['success']);
        $this->assertTrue($stock['in_stock']);
        $this->assertEquals(25, $stock['stock_quantity']);
        $this->assertEquals('In Stock', $stock['status']);
    }

    public function test_ai_ecommerce_tool_service_order_tracking(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Michael',
            'last_name' => 'Scott',
            'email' => 'michael@dundermifflin.com',
            'phone_number' => '+15559876543',
        ]);

        EcommerceOrder::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_order_id' => 'ord_9901',
            'order_number' => '#9901',
            'customer_name' => 'Michael Scott',
            'customer_email' => 'michael@dundermifflin.com',
            'customer_phone' => '+15559876543',
            'total_price' => 349.50,
            'currency' => 'USD',
            'financial_status' => 'paid',
            'fulfillment_status' => 'shipped',
            'tracking_number' => 'FX-990123847',
            'tracking_url' => 'https://www.fedex.com/tracking?tracknumbers=FX-990123847',
            'items_count' => 3,
            'items_summary' => ['Vintage Leather Jacket (x1)', 'Leather Care Balm (x2)'],
            'external_created_at' => now()->subDays(2),
        ]);

        $toolService = app(AiEcommerceToolService::class);
        $orderJson = $toolService->executeTool(
            'track_order_status',
            ['order_number' => '#9901'],
            $this->tenant->id,
            $this->ecommerceConnection->id,
            $contact
        );

        $res = json_decode($orderJson, true);
        $this->assertTrue($res['success']);
        $this->assertEquals('#9901', $res['order']['order_number']);
        $this->assertEquals('shipped', $res['order']['fulfillment_status']);
        $this->assertEquals('FX-990123847', $res['order']['tracking_number']);
    }

    public function test_ai_ecommerce_tool_service_discount_generation_with_cap(): void
    {
        $toolService = app(AiEcommerceToolService::class);
        $settings = [
            'max_discount_percent' => 12,
            'discount_code_prefix' => 'PROMO',
        ];

        // Request 25% discount, but merchant cap is 12%
        $couponJson = $toolService->executeTool(
            'create_discount_coupon',
            ['discount_percent' => 25],
            $this->tenant->id,
            $this->ecommerceConnection->id,
            null,
            $settings
        );

        $coupon = json_decode($couponJson, true);
        $this->assertTrue($coupon['success']);
        $this->assertEquals(12, $coupon['discount_percentage']);
        $this->assertStringStartsWith('PROMO-12-', $coupon['coupon_code']);
    }

    public function test_ai_ecommerce_tool_service_instant_checkout_link(): void
    {
        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_product_id' => 'prod_watch_01',
            'title' => 'Minimalist Quartz Watch',
            'handle' => 'minimalist-quartz-watch',
            'price' => 120.00,
            'currency' => 'USD',
            'sku' => 'WTC-MN-01',
            'stock_quantity' => 10,
            'status' => 'active',
            'external_url' => 'https://omni-demo.myshopify.com/products/minimalist-quartz-watch',
        ]);

        $toolService = app(AiEcommerceToolService::class);
        $linkJson = $toolService->executeTool(
            'generate_checkout_link',
            [
                'product_id_or_sku' => 'WTC-MN-01',
                'quantity' => 2,
                'discount_code' => 'PROMO-10-DISC',
            ],
            $this->tenant->id,
            $this->ecommerceConnection->id
        );

        $link = json_decode($linkJson, true);
        $this->assertTrue($link['success']);
        $this->assertStringContainsString('discount=PROMO-10-DISC', $link['checkout_url']);
    }

    public function test_chatbot_test_endpoint_executes_ecommerce_tools(): void
    {
        $chatbot = AiChatbot::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Sandbox Store Bot',
            'system_prompt' => 'You are a store assistant.',
            'status' => 'active',
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'ecommerce_settings' => [
                'enabled' => true,
                'enable_catalog_search' => true,
                'enable_stock_check' => true,
                'enable_order_tracking' => true,
            ],
            'created_by' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user)->postJson("/api/chatbot/{$chatbot->id}/test", [
            'query' => 'Where is my order #1001?',
        ]);

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertTrue($data['success']);
        $this->assertNotNull($data['reply']);
        $this->assertArrayHasKey('tool_calls', $data);
    }
}
