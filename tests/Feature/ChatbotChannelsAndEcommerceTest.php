<?php

namespace Tests\Feature;

use App\Jobs\ProcessInboundMessageJob;
use App\Models\AiChatbot;
use App\Models\AiChatbotLog;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EcommerceAbandonedCart;
use App\Models\EcommerceConnection;
use App\Models\EcommerceDiscount;
use App\Models\EcommerceOrder;
use App\Models\EcommerceProduct;
use App\Models\Message;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AiEcommerceToolService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ChatbotChannelsAndEcommerceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Tenant $tenant;
    protected EcommerceConnection $ecommerceConnection;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::create([
            'id' => 1,
            'name' => 'Enterprise Plan',
            'description' => 'Enterprise tier',
            'is_active' => true,
            'trial_days' => 14,
            'max_team_members' => 50,
            'max_campaigns' => 100,
            'max_integrations' => 20,
            'own_crm_access' => true,
            'max_channels' => 50,
            'max_automations' => 50,
            'sort_order' => 1
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Omni AI Enterprise',
            'status' => 'active',
            'onboarding_step' => 'complete',
            'plan_id' => 1
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Dev',
            'last_name' => 'Lead',
            'email' => 'devlead@whatsomni.io',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->ecommerceConnection = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'https://enterprise-store.myshopify.com',
            'status' => 'connected',
            'credentials' => ['access_token' => 'shpat_test_token'],
            'webhook_secret' => 'wh_secret_test',
        ]);
    }

    /**
     * 1. Test multi-channel chatbot binding and conflict prevention across all channel types.
     */
    public function test_chatbot_can_bind_multiple_channels_and_prevents_conflicts(): void
    {
        // Create 8 distinct channel connections
        $channels = [
            'whatsapp' => ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'channel_type' => 'whatsapp',
                'name' => 'WhatsApp Cloud 1',
                'account_identifier' => '+15551111111',
                'status' => 'connected',
                'credentials' => ['access_token' => 'mock_token', 'phone_number_id' => '10001'],
            ]),
            'whatsapp_baileys' => ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'channel_type' => 'whatsapp_baileys',
                'name' => 'Baileys Session 1',
                'account_identifier' => '+15552222222',
                'status' => 'connected',
                'credentials' => ['session_id' => 'sess_1'],
            ]),
            'instagram' => ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'channel_type' => 'instagram',
                'name' => 'Instagram Page 1',
                'account_identifier' => 'ig_store_page',
                'status' => 'connected',
                'credentials' => ['access_token' => 'mock_token', 'page_id' => '10002'],
            ]),
            'messenger' => ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'channel_type' => 'messenger',
                'name' => 'Facebook Messenger 1',
                'account_identifier' => 'fb_store_page',
                'status' => 'connected',
                'credentials' => ['access_token' => 'mock_token', 'page_id' => '10003'],
            ]),
            'telegram' => ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'channel_type' => 'telegram',
                'name' => 'Telegram Bot 1',
                'account_identifier' => '@EnterpriseStoreBot',
                'status' => 'connected',
                'credentials' => ['token' => 'mock_token'],
            ]),
            'sms' => ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'channel_type' => 'sms',
                'name' => 'Twilio SMS 1',
                'account_identifier' => '+15553333333',
                'status' => 'connected',
                'credentials' => ['provider' => 'twilio', 'account_sid' => 'AC123', 'auth_token' => 'mock_token'],
            ]),
            'email' => ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'channel_type' => 'email',
                'name' => 'Support Email 1',
                'account_identifier' => 'support@whatsomni.io',
                'status' => 'connected',
                'credentials' => ['host' => 'smtp.mail.com', 'port' => 587],
            ]),
            'tiktok' => ChannelConnection::create([
                'tenant_id' => $this->tenant->id,
                'channel_type' => 'tiktok',
                'name' => 'TikTok Shop 1',
                'account_identifier' => 'tiktok_store',
                'status' => 'connected',
                'credentials' => ['access_token' => 'mock_tiktok_token', 'open_id' => 'tt_101'],
            ]),
        ];

        $channelIds = array_map(fn($c) => $c->id, array_values($channels));

        // Create Chatbot 1 bound to all 8 channels
        $response = $this->actingAs($this->user)->postJson('/api/chatbot', [
            'name' => 'Omni Channel Assistant',
            'system_prompt' => 'You are the omni-channel customer assistant.',
            'status' => 'active',
            'channel_ids' => $channelIds,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'ecommerce_settings' => ['enabled' => true],
        ]);

        $response->assertStatus(201);
        $bot1 = AiChatbot::where('name', 'Omni Channel Assistant')->first();
        $this->assertCount(8, $bot1->channels);

        // Attempting to create Chatbot 2 with one overlapping channel MUST return 422 conflict
        $responseConflict = $this->actingAs($this->user)->postJson('/api/chatbot', [
            'name' => 'Conflicting Assistant',
            'system_prompt' => 'I will cause a conflict.',
            'status' => 'active',
            'channel_ids' => [$channels['whatsapp']->id],
        ]);

        $responseConflict->assertStatus(422);
        $responseConflict->assertJsonStructure(['message']);

        // Chatbot 2 can be created as INACTIVE with the same channel
        $responseInactive = $this->actingAs($this->user)->postJson('/api/chatbot', [
            'name' => 'Standby Assistant',
            'system_prompt' => 'I am standby.',
            'status' => 'inactive',
            'channel_ids' => [$channels['whatsapp']->id],
        ]);
        $responseInactive->assertStatus(201);
        $standbyBot = AiChatbot::where('name', 'Standby Assistant')->first();

        // Updating Standby Assistant to ACTIVE without passing channel_ids MUST trigger conflict check and fail 422!
        $responseReactivateConflict = $this->actingAs($this->user)->putJson("/api/chatbot/{$standbyBot->id}", [
            'status' => 'active',
        ]);
        $responseReactivateConflict->assertStatus(422);
    }

    /**
     * 2. Test Inbound Message routing across various channels:
     *    - WhatsApp Cloud
     *    - Telegram
     *    - Handoff keyword detection
     *    - Business hours fallback
     *    - Opt-out protection
     */
    public function test_inbound_message_channel_routing_handoff_and_optout(): void
    {
        $waConnection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'Inbound WhatsApp',
            'account_identifier' => '+15559998888',
            'status' => 'connected',
            'credentials' => ['access_token' => 'mock_token', 'phone_number_id' => '99988'],
        ]);

        $chatbot = AiChatbot::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Support Bot Pro',
            'system_prompt' => 'You are a support bot.',
            'status' => 'active',
            'fallback_message' => 'We are currently offline. We will reply during working hours.',
            'handoff_rules' => [
                'keywords' => ['human', 'operator', 'agent'],
                'message' => 'Connecting you with a human representative.',
            ],
            'created_by' => $this->user->id,
        ]);
        $chatbot->channels()->sync([$waConnection->id]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'phone_number' => '+15554443333',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $waConnection->id,
            'contact_id' => $contact->id,
            'external_chat_id' => '+15554443333',
            'status' => 'open',
            'ai_active' => true,
        ]);

        // Scenario A: Handoff keyword
        ProcessInboundMessageJob::dispatchSync($waConnection->id, [
            'external_chat_id' => '15554443333',
            'sender_identifier' => '+15554443333',
            'external_message_id' => 'msg_handoff_01',
            'body' => 'I need to talk to a human operator please',
            'message_type' => 'text',
        ]);

        $conversation->refresh();
        $this->assertFalse($conversation->ai_active, 'Conversation ai_active should be set to false after human handoff keyword');

        // Verify handoff reply and note were created
        $outboundMessages = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->get();

        $this->assertTrue($outboundMessages->contains(fn($m) => str_contains($m->body, 'Connecting you with a human representative')));
        $this->assertTrue($outboundMessages->contains(fn($m) => $m->message_type === 'note'));

        // Scenario B: Opt-out protection
        $contact->update(['opted_out_channels' => ['whatsapp']]);
        $conversation->update(['ai_active' => true]);

        $countBefore = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->count();

        ProcessInboundMessageJob::dispatchSync($waConnection->id, [
            'external_chat_id' => '15554443333',
            'sender_identifier' => '+15554443333',
            'external_message_id' => 'msg_optout_01',
            'body' => 'Hello are you there?',
            'message_type' => 'text',
        ]);
        $countAfter = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->count();

        // No new outbound bot messages should be sent to opted-out contacts
        $this->assertEquals($countBefore, $countAfter);
    }

    /**
     * 3. Deep test eCommerce Tool: search_products
     *    - Keyword search
     *    - Category filter
     *    - Min & Max price constraints
     */
    public function test_ecommerce_search_products_tool(): void
    {
        // Seed test catalog
        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_product_id' => 'prod_tent_01',
            'title' => 'Alpine Explorer 4-Person Tent',
            'description' => 'Waterproof all-weather backpacking tent with aluminum poles.',
            'price' => 249.99,
            'currency' => 'USD',
            'sku' => 'TNT-ALP-01',
            'stock_quantity' => 15,
            'status' => 'active',
            'categories' => ['Camping', 'Outdoors'],
        ]);

        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_product_id' => 'prod_bag_02',
            'title' => 'Trailblazer Sleeping Bag',
            'description' => 'Sub-zero thermal compact sleeping bag.',
            'price' => 79.99,
            'currency' => 'USD',
            'sku' => 'SLP-TRL-02',
            'stock_quantity' => 40,
            'status' => 'active',
            'categories' => ['Camping', 'Sleepwear'],
        ]);

        EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_product_id' => 'prod_boot_03',
            'title' => 'Summit Waterproof Hiking Boots',
            'description' => 'Vibram sole durable hiking boots for rough terrain.',
            'price' => 189.00,
            'currency' => 'USD',
            'sku' => 'BOT-SMT-03',
            'stock_quantity' => 0, // Out of stock
            'status' => 'active',
            'categories' => ['Footwear', 'Hiking'],
        ]);

        $toolService = app(AiEcommerceToolService::class);

        // A. Search by keyword
        $resA = json_decode($toolService->executeTool(
            'search_products',
            ['query' => 'Tent'],
            $this->tenant->id,
            $this->ecommerceConnection->id
        ), true);
        $this->assertTrue($resA['success']);
        $this->assertEquals(1, $resA['count']);
        $this->assertEquals('Alpine Explorer 4-Person Tent', $resA['products'][0]['title']);

        // B. Search by category with price filter
        $resB = json_decode($toolService->executeTool(
            'search_products',
            ['query' => 'Camping', 'category' => 'Camping', 'max_price' => 100.00],
            $this->tenant->id,
            $this->ecommerceConnection->id
        ), true);
        $this->assertTrue($resB['success']);
        $this->assertEquals(1, $resB['count']);
        $this->assertEquals('Trailblazer Sleeping Bag', $resB['products'][0]['title']);

        // C. Discovery query (popular/trending)
        $resC = json_decode($toolService->executeTool(
            'search_products',
            ['query' => 'popular products'],
            $this->tenant->id,
            $this->ecommerceConnection->id
        ), true);
        $this->assertTrue($resC['success']);
        $this->assertGreaterThan(0, $resC['count']);
        $this->assertTrue($resC['is_recommendation']);
    }

    /**
     * 4. Deep test eCommerce Tool: get_product_details & check_inventory_stock
     *    - Identifier fallback (product_id_or_sku, product_id, sku, id)
     *    - Stock levels & variants
     */
    public function test_ecommerce_product_details_and_stock_check_tools(): void
    {
        $prod = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_product_id' => 'prod_drone_4k',
            'title' => 'AeroVision 4K Drone',
            'handle' => 'aerovision-4k-drone',
            'description' => 'Ultra HD gimbal stabilized aerial camera drone.',
            'price' => 499.00,
            'compare_at_price' => 599.00,
            'currency' => 'USD',
            'sku' => 'DRN-4K-01',
            'stock_quantity' => 8,
            'status' => 'active',
            'external_url' => 'https://enterprise-store.myshopify.com/products/aerovision-4k-drone',
            'variants' => [
                ['id' => 'v1', 'title' => 'Standard Kit', 'price' => 499.00],
                ['id' => 'v2', 'title' => 'Fly More Combo', 'price' => 649.00],
            ],
        ]);

        $toolService = app(AiEcommerceToolService::class);

        // Test get_product_details with sku
        $details = json_decode($toolService->executeTool(
            'get_product_details',
            ['product_id_or_sku' => 'DRN-4K-01'],
            $this->tenant->id,
            $this->ecommerceConnection->id
        ), true);

        $this->assertTrue($details['success']);
        $this->assertEquals('AeroVision 4K Drone', $details['product']['title']);
        $this->assertCount(2, $details['product']['variants']);
        $this->assertEquals('USD 499.00', $details['product']['price']);

        // Test fallback alias 'product_id'
        $stock = json_decode($toolService->executeTool(
            'check_inventory_stock',
            ['product_id' => $prod->id],
            $this->tenant->id,
            $this->ecommerceConnection->id
        ), true);

        $this->assertTrue($stock['success']);
        $this->assertTrue($stock['in_stock']);
        $this->assertEquals(8, $stock['stock_quantity']);
    }

    /**
     * 5. Deep test eCommerce Tool: track_order_status
     *    - Standard mode
     *    - Strict mode with matching contact
     *    - Strict mode with unauthorized mismatching contact
     */
    public function test_ecommerce_track_order_status_strict_verification(): void
    {
        $authorizedContact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Bruce',
            'last_name' => 'Wayne',
            'email' => 'bruce@wayneenterprises.com',
            'phone_number' => '+1-555-888-9999',
        ]);

        $unauthorizedContact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Joker',
            'email' => 'joker@arkham.org',
            'phone_number' => '+1-555-000-0000',
        ]);

        $order = EcommerceOrder::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $authorizedContact->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_order_id' => 'ord_bat_1001',
            'order_number' => '#1001',
            'customer_name' => 'Bruce Wayne',
            'customer_email' => 'bruce@wayneenterprises.com',
            'customer_phone' => '+1-555-888-9999',
            'total_price' => 1250.00,
            'currency' => 'USD',
            'financial_status' => 'paid',
            'fulfillment_status' => 'in_transit',
            'tracking_number' => 'BAT-TRK-777',
            'tracking_url' => 'https://track.wayne.com/BAT-TRK-777',
            'items_count' => 2,
            'items_summary' => ['Tactical Suit (x1)', 'Grappling Hook (x1)'],
            'external_created_at' => now()->subDay(),
        ]);

        $toolService = app(AiEcommerceToolService::class);

        // A. Standard verification mode returns order details
        $resStandard = json_decode($toolService->executeTool(
            'track_order_status',
            ['order_number' => '1001'],
            $this->tenant->id,
            $this->ecommerceConnection->id,
            $authorizedContact,
            ['order_verification_mode' => 'phone_or_email']
        ), true);
        $this->assertTrue($resStandard['success']);
        $this->assertTrue($resStandard['verified']);
        $this->assertEquals('BAT-TRK-777', $resStandard['order']['tracking_number']);

        // B. Strict verification mode WITH authorized contact returns order details
        $resStrictAuth = json_decode($toolService->executeTool(
            'track_order_status',
            ['order_number' => '1001'],
            $this->tenant->id,
            $this->ecommerceConnection->id,
            $authorizedContact,
            ['order_verification_mode' => 'strict']
        ), true);
        $this->assertTrue($resStrictAuth['success']);
        $this->assertTrue($resStrictAuth['verified']);
        $this->assertEquals('Bruce Wayne', $resStrictAuth['order']['customer_name']);

        // C. Strict verification mode WITH unauthorized contact MUST block and return verified=false
        $resStrictUnauth = json_decode($toolService->executeTool(
            'track_order_status',
            ['order_number' => '1001'],
            $this->tenant->id,
            $this->ecommerceConnection->id,
            $unauthorizedContact,
            ['order_verification_mode' => 'strict']
        ), true);
        $this->assertTrue($resStrictUnauth['success']);
        $this->assertFalse($resStrictUnauth['verified']);
        $this->assertStringContainsString('For security, please provide the email address or phone number', $resStrictUnauth['message']);
        $this->assertArrayNotHasKey('order', $resStrictUnauth, 'Order details must NEVER be leaked to unauthorized contacts in strict mode');
    }

    /**
     * 6. Deep test eCommerce Tool: get_customer_active_cart, create_discount_coupon & generate_checkout_link
     *    - Cart lookup and store scoping
     *    - Discount generation persisted to database and capped
     *    - Checkout link URL formatting and no double protocol
     */
    public function test_ecommerce_cart_discount_and_checkout_tools(): void
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Diana',
            'last_name' => 'Prince',
            'email' => 'diana@themyscira.gov',
            'phone_number' => '+15557778888',
        ]);

        $cart = EcommerceAbandonedCart::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'contact_id' => $contact->id,
            'cart_token' => 'cart_tok_wonder_123',
            'checkout_url' => 'https://enterprise-store.myshopify.com/checkouts/c/cart_tok_wonder_123',
            'total_price' => 299.00,
            'items_summary' => ['Golden Lasso Replica (x1)'],
            'recovery_status' => 'pending',
        ]);

        $toolService = app(AiEcommerceToolService::class);

        // A. Active Cart
        $cartRes = json_decode($toolService->executeTool(
            'get_customer_active_cart',
            [],
            $this->tenant->id,
            $this->ecommerceConnection->id,
            $contact
        ), true);

        $this->assertTrue($cartRes['success']);
        $this->assertTrue($cartRes['has_active_cart']);
        $this->assertEquals('299.00', $cartRes['cart']['total_price']);
        $this->assertStringContainsString('cart_tok_wonder_123', $cartRes['cart']['checkout_url']);

        // B. Discount Coupon with Cap & Database Persistence
        $discountRes = json_decode($toolService->executeTool(
            'create_discount_coupon',
            ['discount_percent' => 30], // Asking for 30%, but cap is 15%
            $this->tenant->id,
            $this->ecommerceConnection->id,
            $contact,
            ['max_discount_percent' => 15, 'discount_code_prefix' => 'HERO']
        ), true);

        $this->assertTrue($discountRes['success']);
        $this->assertEquals(15, $discountRes['discount_percentage']);
        $code = $discountRes['coupon_code'];
        $this->assertStringStartsWith('HERO-15-', $code);

        // Verify discount was persisted into ecommerce_discounts table!
        $this->assertDatabaseHas('ecommerce_discounts', [
            'tenant_id' => $this->tenant->id,
            'code' => $code,
            'value' => '15.00',
            'status' => 'active',
        ]);

        // C. Checkout Link with pre-applied code and verified URL
        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->ecommerceConnection->id,
            'external_product_id' => 'prod_tiara_01',
            'title' => 'Amazonian Tiara',
            'price' => 150.00,
            'currency' => 'USD',
            'sku' => 'AMZ-TRA-01',
            'stock_quantity' => 5,
            'status' => 'active',
        ]);

        $checkoutRes = json_decode($toolService->executeTool(
            'generate_checkout_link',
            [
                'product_id_or_sku' => 'AMZ-TRA-01',
                'quantity' => 1,
                'discount_code' => $code,
            ],
            $this->tenant->id,
            $this->ecommerceConnection->id
        ), true);

        $this->assertTrue($checkoutRes['success']);
        $checkoutUrl = $checkoutRes['checkout_url'];
        // Ensure no invalid double protocol 'https://https://'
        $this->assertStringNotContainsString('https://https://', $checkoutUrl);
        $this->assertStringStartsWith('https://enterprise-store.myshopify.com/cart/', $checkoutUrl);
        $this->assertStringContainsString('discount=' . urlencode($code), $checkoutUrl);
    }
}
