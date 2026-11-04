<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EcommerceConnection;
use App\Models\EcommerceProduct;
use App\Models\Flow;
use App\Models\FlowExecution;
use App\Models\FlowVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Flow\FlowRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FlowEcommerceExecutionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Contact $contact;
    protected ChannelConnection $channelConn;
    protected Conversation $conversation;
    protected EcommerceConnection $connection;
    protected EcommerceProduct $product1;
    protected EcommerceProduct $product2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Test Store Tenant',
            'status' => 'active',
            'onboarding_step' => 'complete',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'Admin',
            'email' => 'alice@teststore.com',
            'password' => \Illuminate\Support\Facades\Hash::make('Secret123!'),
            'status' => 'active',
        ]);

        $this->contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'Smith',
            'phone' => '+15551234567',
        ]);

        $this->channelConn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsApp Line',
            'credentials' => ['phone_number' => '+15550001111'],
        ]);

        $this->conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $this->channelConn->id,
            'external_chat_id' => '+15551234567',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        $this->connection = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'my-shop.myshopify.com',
            'credentials' => ['access_token' => 'shpat_test123'],
            'status' => 'connected',
        ]);

        $this->product1 = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->connection->id,
            'external_product_id' => 'prod_1001',
            'title' => 'Vintage Leather Jacket',
            'handle' => 'vintage-leather-jacket',
            'sku' => 'JKT-LTH-01',
            'description' => 'Genuine vintage brown leather jacket.',
            'price' => 149.99,
            'currency' => 'USD',
            'stock_quantity' => 5,
            'status' => 'active',
            'variants' => [
                ['id' => 'var_9001', 'title' => 'Medium / Brown', 'price' => 149.99, 'inventory_quantity' => 5]
            ],
            'images' => [
                'https://cdn.shopify.com/products/jacket.jpg'
            ]
        ]);

        $this->product2 = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $this->connection->id,
            'external_product_id' => 'prod_1002',
            'title' => 'Running Sneakers',
            'handle' => 'running-sneakers',
            'sku' => 'SNK-RUN-02',
            'description' => 'Lightweight running shoes.',
            'price' => 89.99,
            'currency' => 'USD',
            'stock_quantity' => 0,
            'status' => 'active',
        ]);
    }

    public function test_search_product_node_finds_matching_product_and_sets_context()
    {
        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Search Product Flow',
            'trigger_type' => 'inbound_message',
            'is_active' => true,
        ]);

        $definition = [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'trigger',
                    'data' => ['trigger_type' => 'inbound_message'],
                ],
                [
                    'id' => 'search_node_1',
                    'type' => 'search_product',
                    'data' => [
                        'query' => 'leather',
                        'limit' => 3,
                        'in_stock_only' => false,
                    ],
                ],
            ],
            'edges' => [
                [
                    'id' => 'e1',
                    'source' => 'trigger_1',
                    'target' => 'search_node_1',
                ],
            ],
        ];

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => $definition,
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => [
                'inbound_message_body' => 'show me leather'
            ]
        ]);

        $runner = app(FlowRunner::class);
        $runner->execute($execution);
        $execution->refresh();

        $context = $execution->context;

        $this->assertEquals($this->product1->id, $context['product_id']);
        $this->assertEquals('Vintage Leather Jacket', $context['product_title']);
        $this->assertEquals(149.99, $context['product_price']);
        $this->assertStringContainsString('Vintage Leather Jacket', $context['products_list']);
        $this->assertStringContainsString('https://my-shop.myshopify.com/products/vintage-leather-jacket', $context['product_url']);
    }

    public function test_get_product_node_fetches_by_sku()
    {
        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Get Product By SKU Flow',
            'trigger_type' => 'inbound_message',
            'is_active' => true,
        ]);

        $definition = [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'trigger',
                    'data' => ['trigger_type' => 'inbound_message'],
                ],
                [
                    'id' => 'get_node_1',
                    'type' => 'get_product',
                    'data' => [
                        'lookup_by' => 'sku',
                        'sku' => 'JKT-LTH-01',
                    ],
                ],
            ],
            'edges' => [
                [
                    'id' => 'e1',
                    'source' => 'trigger_1',
                    'target' => 'get_node_1',
                ],
            ],
        ];

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => $definition,
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => []
        ]);

        $runner = app(FlowRunner::class);
        $runner->execute($execution);
        $execution->refresh();

        $context = $execution->context;

        $this->assertEquals($this->product1->id, $context['product_id']);
        $this->assertEquals('Vintage Leather Jacket', $context['product_title']);
        $this->assertEquals('JKT-LTH-01', $context['product_sku']);
        $this->assertEquals(5, $context['product_stock']);
    }

    public function test_check_stock_node_branches_correctly()
    {
        // 1. Check in-stock product (product1 has stock = 5)
        $flow1 = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Check In Stock Flow',
            'trigger_type' => 'inbound_message',
            'is_active' => true,
        ]);

        $definition1 = [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'trigger',
                    'data' => ['trigger_type' => 'inbound_message'],
                ],
                [
                    'id' => 'stock_check_1',
                    'type' => 'check_stock',
                    'data' => [
                        'source_mode' => 'select',
                        'product_id' => (string)$this->product1->id,
                        'operator' => 'in_stock',
                    ],
                ],
            ],
            'edges' => [
                [
                    'id' => 'e1',
                    'source' => 'trigger_1',
                    'target' => 'stock_check_1',
                ],
            ],
        ];

        $version1 = FlowVersion::create([
            'flow_id' => $flow1->id,
            'version_number' => 1,
            'definition' => $definition1,
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $execution1 = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow1->id,
            'flow_version_id' => $version1->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => []
        ]);

        $runner = app(FlowRunner::class);
        $runner->execute($execution1);
        $execution1->refresh();

        $this->assertEquals(true, $execution1->context['is_in_stock']);
        $this->assertEquals(5, $execution1->context['stock_quantity']);

        // 2. Check out-of-stock product (product2 has stock = 0)
        $flow2 = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Check Out of Stock Flow',
            'trigger_type' => 'inbound_message',
            'is_active' => true,
        ]);

        $definition2 = [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'trigger',
                    'data' => ['trigger_type' => 'inbound_message'],
                ],
                [
                    'id' => 'stock_check_2',
                    'type' => 'check_stock',
                    'data' => [
                        'source_mode' => 'select',
                        'product_id' => (string)$this->product2->id,
                        'operator' => 'in_stock',
                    ],
                ],
            ],
            'edges' => [
                [
                    'id' => 'e1',
                    'source' => 'trigger_1',
                    'target' => 'stock_check_2',
                ],
            ],
        ];

        $version2 = FlowVersion::create([
            'flow_id' => $flow2->id,
            'version_number' => 1,
            'definition' => $definition2,
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $execution2 = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow2->id,
            'flow_version_id' => $version2->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => []
        ]);

        $runner->execute($execution2);
        $execution2->refresh();

        $this->assertEquals(false, $execution2->context['is_in_stock']);
        $this->assertEquals(0, $execution2->context['stock_quantity']);
    }

    public function test_send_checkout_link_generates_shopify_cart_permalink()
    {
        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Send Checkout Link Flow',
            'trigger_type' => 'inbound_message',
            'is_active' => true,
        ]);

        $definition = [
            'nodes' => [
                [
                    'id' => 'trigger_1',
                    'type' => 'trigger',
                    'data' => ['trigger_type' => 'inbound_message'],
                ],
                [
                    'id' => 'checkout_node_1',
                    'type' => 'send_checkout_link',
                    'data' => [
                        'link_type' => 'product_checkout',
                        'product_id' => (string)$this->product1->id,
                        'quantity' => 2,
                        'discount_code' => 'SAVE10',
                    ],
                ],
            ],
            'edges' => [
                [
                    'id' => 'e1',
                    'source' => 'trigger_1',
                    'target' => 'checkout_node_1',
                ],
            ],
        ];

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => $definition,
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => []
        ]);

        $runner = app(FlowRunner::class);
        $runner->execute($execution);
        $execution->refresh();

        $context = $execution->context;

        $this->assertStringContainsString('https://my-shop.myshopify.com/cart/var_9001:2?discount=SAVE10', $context['checkout_url']);
    }
}
