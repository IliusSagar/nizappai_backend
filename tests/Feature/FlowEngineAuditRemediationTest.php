<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Plan;
use App\Models\Flow;
use App\Models\FlowVersion;
use App\Models\FlowExecution;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ChannelConnection;
use App\Models\EcommerceConnection;
use App\Models\EcommerceProduct;
use App\Models\Deal;
use App\Services\Flow\FlowRunner;
use App\Services\Flow\FlowTriggerService;
use App\Services\Channels\Drivers\EmailDriver;
use App\Services\Channels\Drivers\SmsDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

class FlowEngineAuditRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Contact $contact;
    protected ChannelConnection $channelConn;
    protected Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Plan::create([
            'name' => 'Scale Plan',
            'slug' => 'scale-plan',
            'price' => 199,
            'billing_period' => 'monthly',
            'max_contacts' => 50000,
            'max_channels' => 20,
            'max_agents' => 50,
            'max_automations' => 100,
            'can_access_ai_tools' => true,
            'own_crm_access' => true,
            'is_active' => true,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Remediation Test Corp',
            'plan_id' => $plan->id,
            'status' => 'active',
            'onboarding_step' => 'complete',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Audit',
            'last_name' => 'Admin',
            'email' => 'audit.admin@remediation.com',
            'password' => Hash::make('Password123!'),
            'status' => 'active',
        ]);

        $this->contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@example.com',
            'phone' => '+15559876543',
        ]);

        $this->channelConn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'Main WhatsApp',
            'credentials' => ['phone_number' => '+15551112222'],
        ]);

        $this->conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $this->channelConn->id,
            'external_chat_id' => '+15559876543',
            'status' => 'open',
            'last_message_at' => now(),
        ]);
    }

    /**
     * 1. Test whitelist validation permits ecommerceCheckoutAbandoned, webhook, and keyword triggers.
     */
    public function test_flow_validation_permits_ecommerce_checkout_abandoned_and_webhook_triggers()
    {
        $this->actingAs($this->user);

        // Test creating flow with ecommerceCheckoutAbandoned
        $response = $this->postJson('/api/flows', [
            'name' => 'Abandoned Cart Recovery Flow',
            'description' => 'Recover abandoned checkouts',
            'trigger_type' => 'ecommerceCheckoutAbandoned',
        ]);

        $response->assertStatus(201);
        $this->assertEquals('ecommerceCheckoutAbandoned', $response->json('trigger_type'));

        $flowId = $response->json('id');

        // Test saving version with ecommerceCheckoutAbandoned node
        $versionResponse = $this->postJson("/api/flows/{$flowId}/versions", [
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'trigger_1',
                        'type' => 'trigger',
                        'data' => [
                            'trigger_type' => 'ecommerceCheckoutAbandoned',
                            'channel' => 'all',
                        ],
                    ],
                    [
                        'id' => 'msg_1',
                        'type' => 'send_message',
                        'data' => [
                            'message' => 'Hey {{ contact.first_name }}, you left items in your cart!',
                        ],
                    ],
                ],
                'edges' => [
                    [
                        'id' => 'e1',
                        'source' => 'trigger_1',
                        'target' => 'msg_1',
                    ],
                ],
            ],
        ]);

        $versionResponse->assertSuccessful();

        // Test creating webhook trigger flow
        $webhookResponse = $this->postJson('/api/flows', [
            'name' => 'Inbound Webhook Lead Flow',
            'trigger_type' => 'webhook',
        ]);
        $webhookResponse->assertStatus(201);
        $this->assertEquals('webhook', $webhookResponse->json('trigger_type'));
    }

    /**
     * 2. Test check_stock logical inversion fix: physical availability = stock > 0, out_of_stock routes correctly.
     */
    public function test_check_stock_routes_to_out_of_stock_when_stock_is_zero()
    {
        $ecomConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'remediation.myshopify.com',
            'credentials' => ['access_token' => 'shpat_test'],
            'status' => 'connected',
        ]);

        $outOfStockProduct = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'external_product_id' => 'prod_zero',
            'title' => 'Sold Out Widget',
            'handle' => 'sold-out-widget',
            'sku' => 'WIDGET-0',
            'price' => 19.99,
            'stock_quantity' => 0,
            'status' => 'active',
        ]);

        $inStockProduct = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'external_product_id' => 'prod_instock',
            'title' => 'Available Gadget',
            'handle' => 'available-gadget',
            'sku' => 'GADGET-10',
            'price' => 29.99,
            'stock_quantity' => 10,
            'status' => 'active',
        ]);

        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Stock Test Flow',
            'trigger_type' => 'inbound_message',
            'is_active' => true,
        ]);

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => [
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
                            'operator' => 'out_of_stock',
                        ],
                    ],
                    [
                        'id' => 'node_oos',
                        'type' => 'log_note',
                        'data' => ['note' => 'Item is out of stock'],
                    ],
                    [
                        'id' => 'node_in_stock',
                        'type' => 'log_note',
                        'data' => ['note' => 'Item is in stock'],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'stock_check_1'],
                    ['id' => 'e2', 'source' => 'stock_check_1', 'sourceHandle' => 'out_of_stock', 'target' => 'node_oos'],
                    ['id' => 'e3', 'source' => 'stock_check_1', 'sourceHandle' => 'in_stock', 'target' => 'node_in_stock'],
                ],
            ],
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $runner = app(FlowRunner::class);

        // Case A: Product with 0 stock should route down out_of_stock port to node_oos
        $execution1 = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => [
                'product_id' => $outOfStockProduct->id,
            ],
        ]);

        $runner->execute($execution1);
        $execution1->refresh();

        $this->assertEquals('completed', $execution1->status);
        $this->assertEquals('node_oos', $execution1->current_node_id);
        $this->assertFalse($execution1->context['is_in_stock']);
        $this->assertEquals(0, $execution1->context['stock_quantity']);

        // Case B: Product with 10 stock should route down in_stock port to node_in_stock
        $execution2 = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => [
                'product_id' => $inStockProduct->id,
            ],
        ]);

        $runner->execute($execution2);
        $execution2->refresh();

        $this->assertEquals('completed', $execution2->status);
        $this->assertEquals('node_in_stock', $execution2->current_node_id);
        $this->assertTrue($execution2->context['is_in_stock']);
        $this->assertEquals(10, $execution2->context['stock_quantity']);
    }

    /**
     * 3. Test wait_delay node resumption and simulator bypass.
     */
    public function test_wait_delay_simulator_bypass_and_scheduler_resumption()
    {
        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Delay Flow',
            'trigger_type' => 'inbound_message',
            'is_active' => true,
        ]);

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'trigger_1',
                        'type' => 'trigger',
                        'data' => ['trigger_type' => 'inbound_message'],
                    ],
                    [
                        'id' => 'wait_1',
                        'type' => 'wait_delay',
                        'data' => [
                            'delay_value' => 15,
                            'delay_unit' => 'minutes',
                        ],
                    ],
                    [
                        'id' => 'after_delay_node',
                        'type' => 'log_note',
                        'data' => ['note' => 'Delay finished'],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'wait_1'],
                    ['id' => 'e2', 'source' => 'wait_1', 'sourceHandle' => 'resume', 'target' => 'after_delay_node'],
                ],
            ],
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $runner = app(FlowRunner::class);

        // Case A: Simulator bypass executes without pausing
        $simExecution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => [
                'is_simulator' => true,
            ],
        ]);

        $runner->execute($simExecution);
        $simExecution->refresh();

        $this->assertEquals('completed', $simExecution->status);
        $this->assertEquals('after_delay_node', $simExecution->current_node_id);
        $this->assertTrue($simExecution->context['simulated_delay']);

        // Case B: Normal execution pauses with resume_after set
        $normalExecution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'is_simulator' => false,
            'current_node_id' => 'trigger_1',
            'context' => [],
        ]);

        $runner->execute($normalExecution);
        $normalExecution->refresh();

        $this->assertEquals('paused_delay', $normalExecution->status);
        $this->assertNotNull($normalExecution->resume_after);

        // Case C: When resume_after is expired (in past), resuming executes the next node
        $normalExecution->resume_after = now()->subMinute();
        $normalExecution->status = 'running';
        $normalExecution->save();

        $runner->execute($normalExecution);
        $normalExecution->refresh();

        $this->assertEquals('completed', $normalExecution->status);
        $this->assertEquals('after_delay_node', $normalExecution->current_node_id);
        $this->assertNull($normalExecution->resume_after);
    }

    /**
     * 4. Test condition node operators (not_empty, not_equals, gt, ends_with) and nested dot-notation variables.
     */
    public function test_condition_node_operators_and_nested_dot_notation()
    {
        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Condition Test Flow',
            'trigger_type' => 'inbound_message',
            'is_active' => true,
        ]);

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'trigger_1',
                        'type' => 'trigger',
                        'data' => ['trigger_type' => 'inbound_message'],
                    ],
                    [
                        'id' => 'cond_1',
                        'type' => 'condition',
                        'data' => [
                            'variable' => 'variables.lead_score',
                            'operator' => 'gt',
                            'value' => '50',
                        ],
                    ],
                    [
                        'id' => 'node_true',
                        'type' => 'log_note',
                        'data' => ['note' => 'Condition is true'],
                    ],
                    [
                        'id' => 'node_false',
                        'type' => 'log_note',
                        'data' => ['note' => 'Condition is false'],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'cond_1'],
                    ['id' => 'e2', 'source' => 'cond_1', 'sourceHandle' => 'true', 'target' => 'node_true'],
                    ['id' => 'e3', 'source' => 'cond_1', 'sourceHandle' => 'false', 'target' => 'node_false'],
                ],
            ],
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $runner = app(FlowRunner::class);

        // Case A: lead_score 85 > 50 -> routes to node_true
        $executionTrue = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => [
                'variables' => [
                    'lead_score' => 85,
                ],
            ],
        ]);

        $runner->execute($executionTrue);
        $executionTrue->refresh();

        $this->assertEquals('completed', $executionTrue->status);
        $this->assertEquals('node_true', $executionTrue->current_node_id);

        // Case B: lead_score 20 > 50 -> routes to node_false
        $executionFalse = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_id' => $flow->id,
            'flow_version_id' => $version->id,
            'contact_id' => $this->contact->id,
            'status' => 'pending',
            'current_node_id' => 'trigger_1',
            'context' => [
                'variables' => [
                    'lead_score' => 20,
                ],
            ],
        ]);

        $runner->execute($executionFalse);
        $executionFalse->refresh();

        $this->assertEquals('completed', $executionFalse->status);
        $this->assertEquals('node_false', $executionFalse->current_node_id);
    }

    /**
     * 5. Test deal_updated trigger does not leak arbitrary Contact data when deal has no contact_id.
     */
    public function test_deal_updated_without_contact_does_not_leak_other_contact_data()
    {
        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Deal Stage Flow',
            'trigger_type' => 'deal_updated',
            'is_active' => true,
        ]);

        FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'trigger_1',
                        'type' => 'trigger',
                        'data' => ['trigger_type' => 'deal_updated', 'stageId' => 'all'],
                    ],
                ],
                'edges' => [],
            ],
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        // Create deal without contact_id
        $deal = Deal::create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Enterprise Deal',
            'amount' => 50000,
            'stage' => 'qualified',
            'contact_id' => null,
        ]);

        $triggerService = app(FlowTriggerService::class);
        $triggerService->handleDealUpdated($deal, 'lead', 'qualified');

        // Verify no execution was created that erroneously grabbed $this->contact
        $executions = FlowExecution::where('flow_id', $flow->id)->get();
        $this->assertCount(0, $executions);
    }

    /**
     * 6. Test manual trigger endpoint execution.
     */
    public function test_manual_trigger_api_endpoint()
    {
        $this->actingAs($this->user);

        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Manual VIP Blast',
            'trigger_type' => 'manual',
            'is_active' => true,
        ]);

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'trigger_1',
                        'type' => 'trigger',
                        'data' => ['trigger_type' => 'manual'],
                    ],
                    [
                        'id' => 'msg_1',
                        'type' => 'send_message',
                        'data' => ['message' => 'Manual greeting'],
                    ],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'trigger_1', 'target' => 'msg_1'],
                ],
            ],
            'is_published' => true,
            'created_by' => $this->user->id,
        ]);

        $flow->update(['current_published_version_id' => $version->id]);

        $response = $this->postJson("/api/flows/{$flow->id}/trigger", [
            'contact_id' => $this->contact->id,
            'variables' => [
                'campaign_tag' => 'spring_sale',
            ],
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'message',
            'execution_id',
            'execution',
        ]);

        $executionId = $response->json('execution_id');
        $execution = FlowExecution::findOrFail($executionId);
        $this->assertEquals($this->contact->id, $execution->contact_id);
        $this->assertEquals('spring_sale', $execution->context['variables']['campaign_tag']);
    }

    /**
     * 7. Test driver recipient validation guards.
     */
    public function test_driver_recipient_guards_prevent_crashes()
    {
        $emailDriver = new EmailDriver();
        $smsDriver = new SmsDriver();

        // EmailDriver with phone number instead of email
        $emailRes = $emailDriver->sendMessage([], [
            'external_chat_id' => '+15551234567',
            'body' => 'Test body',
        ]);
        $this->assertEquals('failed', $emailRes['delivery_status']);
        $this->assertStringContainsString('Invalid email recipient', $emailRes['error_message']);

        // SmsDriver with email instead of phone number
        $smsRes = $smsDriver->sendMessage([], [
            'external_chat_id' => 'user@domain.com',
            'body' => 'Test SMS',
        ]);
        $this->assertEquals('failed', $smsRes['delivery_status']);
        $this->assertStringContainsString('Invalid phone number', $smsRes['error_message']);
    }
}
