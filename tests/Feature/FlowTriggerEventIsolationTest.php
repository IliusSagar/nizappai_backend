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
use App\Models\Message;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\ChannelConnection;
use App\Jobs\ProcessInboundMessageJob;
use App\Services\Flow\FlowTriggerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

class FlowTriggerEventIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $connection;
    protected Contact $contact;
    protected Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Plan::create([
            'name' => 'Enterprise Plan',
            'slug' => 'enterprise-plan',
            'price' => 299,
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
            'company_name' => 'Trigger Isolation Lab',
            'plan_id' => $plan->id,
            'status' => 'active',
            'onboarding_step' => 'complete',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Automation',
            'last_name' => 'Admin',
            'email' => 'admin@triggeriso.test',
            'password' => \Illuminate\Support\Facades\Hash::make('password123'),
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'Support WhatsApp',
            'status' => 'connected',
            'credentials' => ['phone_number_id' => '15550001122'],
        ]);

        $this->contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'Smith',
            'phone' => '15559998877',
            'lifecycle_stage' => 'lead',
        ]);

        $this->conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->connection->id,
            'contact_id' => $this->contact->id,
            'external_chat_id' => '15559998877',
            'status' => 'open',
        ]);
    }

    /**
     * Helper to create a published flow.
     */
    protected function createPublishedFlow(string $name, string $triggerType, array $triggerData = [], ?array $triggerKeywords = null): Flow
    {
        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'trigger_type' => $triggerType,
            'trigger_keywords' => $triggerKeywords,
            'channel_type' => 'omnichannel',
            'is_active' => true,
        ]);

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'is_published' => true,
            'created_by' => $this->user->id,
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'trigger_1',
                        'type' => $triggerType,
                        'position' => ['x' => 100, 'y' => 100],
                        'data' => array_merge([
                            'title' => 'Trigger Node',
                            'is_root_trigger' => true,
                        ], $triggerData),
                    ],
                    [
                        'id' => 'node_msg',
                        'type' => 'send_message',
                        'position' => ['x' => 100, 'y' => 250],
                        'data' => [
                            'title' => 'Response Message',
                            'body' => 'Flow executed for: ' . $name,
                        ],
                    ],
                ],
                'edges' => [
                    [
                        'id' => 'e1',
                        'source' => 'trigger_1',
                        'target' => 'node_msg',
                    ],
                ],
            ],
        ]);

        $flow->update(['current_published_version_id' => $version->id]);
        return $flow;
    }

    /**
     * Test 1: Inbound message with specific keyword only triggers when keyword is present.
     */
    public function test_inbound_message_with_keyword_does_not_trigger_on_arbitrary_message(): void
    {
        // Flow configured with trigger keyword "pricing"
        $flow = $this->createPublishedFlow(
            'Pricing Inquiry Flow',
            'inbound_message',
            ['matchType' => 'keyword_match', 'keyword' => 'pricing, cost, quote'],
            ['pricing', 'cost', 'quote']
        );

        // Dispatch inbound message "Hello good morning" (does not contain pricing/cost/quote)
        $msg = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'Hello good morning',
        ]);

        $handled = app(FlowTriggerService::class)->handleInboundMessage($msg, $this->conversation, $this->connection, $this->contact);

        $this->assertFalse($handled, 'Flow should not have handled message lacking the trigger word');
        $this->assertEquals(0, FlowExecution::where('flow_version_id', $flow->current_published_version_id)->count());

        // Now dispatch inbound message "Can you tell me the pricing?" (contains keyword)
        $msgWithKeyword = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'Can you tell me the pricing?',
        ]);

        $handled2 = app(FlowTriggerService::class)->handleInboundMessage($msgWithKeyword, $this->conversation, $this->connection, $this->contact);

        $this->assertTrue($handled2, 'Flow should have triggered on matching keyword');
        $this->assertEquals(1, FlowExecution::where('flow_version_id', $flow->current_published_version_id)->count());
    }

    /**
     * Test 2: Inbound message trigger type='keyword' works identically.
     */
    public function test_keyword_trigger_type_only_triggers_on_matching_keyword(): void
    {
        $flow = $this->createPublishedFlow(
            'Support Keyword Flow',
            'keyword',
            ['matchType' => 'keyword_match', 'keyword' => 'help, support'],
            ['help', 'support']
        );

        // Non-matching
        $msg = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'What are your hours today?',
        ]);

        $handled = app(FlowTriggerService::class)->handleInboundMessage($msg, $this->conversation, $this->connection, $this->contact);
        $this->assertFalse($handled);
        $this->assertEquals(0, FlowExecution::count());

        // Matching
        $msgMatch = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'I need some help please',
        ]);

        $handledMatch = app(FlowTriggerService::class)->handleInboundMessage($msgMatch, $this->conversation, $this->connection, $this->contact);
        $this->assertTrue($handledMatch);
        $this->assertEquals(1, FlowExecution::count());
    }

    /**
     * Test 3: Catch-all "Any Incoming Message" flow fires only when no keyword flow matches.
     */
    public function test_catch_all_inbound_flow_and_keyword_flow_coexistence(): void
    {
        // 1. Keyword Flow
        $keywordFlow = $this->createPublishedFlow(
            'Demo Keyword Flow',
            'inbound_message',
            ['matchType' => 'keyword_match', 'keyword' => 'demo'],
            ['demo']
        );

        // 2. Catch-All Flow
        $catchAllFlow = $this->createPublishedFlow(
            'Catch-All Inbound Flow',
            'inbound_message',
            ['matchType' => 'any_message']
        );

        // Case A: Message with keyword "demo" -> should execute keyword flow ONLY
        $msgKeyword = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'I would love to book a demo',
        ]);

        app(FlowTriggerService::class)->handleInboundMessage($msgKeyword, $this->conversation, $this->connection, $this->contact);

        $this->assertEquals(1, FlowExecution::where('flow_version_id', $keywordFlow->current_published_version_id)->count());
        $this->assertEquals(0, FlowExecution::where('flow_version_id', $catchAllFlow->current_published_version_id)->count());

        // Clean up executions for next assertion
        FlowExecution::query()->delete();

        // Case B: Message without keyword -> should execute catch-all flow ONLY
        $msgNormal = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'Hello there!',
        ]);

        app(FlowTriggerService::class)->handleInboundMessage($msgNormal, $this->conversation, $this->connection, $this->contact);

        $this->assertEquals(0, FlowExecution::where('flow_version_id', $keywordFlow->current_published_version_id)->count());
        $this->assertEquals(1, FlowExecution::where('flow_version_id', $catchAllFlow->current_published_version_id)->count());
    }

    /**
     * Test 4: Contact Created trigger only fires on contact creation, never on inbound messages.
     */
    public function test_contact_created_trigger_isolation(): void
    {
        $contactFlow = $this->createPublishedFlow(
            'New Lead Welcome Flow',
            'contact_created',
            []
        );

        // 1. Inbound message must NOT trigger contact_created flow
        $msg = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'Testing inbound message',
        ]);

        $handled = app(FlowTriggerService::class)->handleInboundMessage($msg, $this->conversation, $this->connection, $this->contact);
        $this->assertFalse($handled);
        $this->assertEquals(0, FlowExecution::where('flow_version_id', $contactFlow->current_published_version_id)->count());

        // 2. Creating a contact via API triggers the flow
        $response = $this->actingAs($this->user)->postJson('/api/contacts', [
            'first_name' => 'Bob',
            'last_name' => 'Marley',
            'email' => 'bob@reggae.test',
            'phone' => '15557778899',
        ]);

        $response->assertStatus(201);
        $this->assertEquals(1, FlowExecution::where('flow_version_id', $contactFlow->current_published_version_id)->count());
    }

    /**
     * Test 5: Deal Updated trigger only fires on deal stage updates, never on inbound messages.
     */
    public function test_deal_updated_trigger_isolation(): void
    {
        $dealFlow = $this->createPublishedFlow(
            'Closed Won Automation Flow',
            'deal_updated',
            ['stageId' => 'won']
        );

        // 1. Inbound message must NOT trigger deal_updated flow
        $msg = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'We won the deal!',
        ]);

        $handled = app(FlowTriggerService::class)->handleInboundMessage($msg, $this->conversation, $this->connection, $this->contact);
        $this->assertFalse($handled);
        $this->assertEquals(0, FlowExecution::where('flow_version_id', $dealFlow->current_published_version_id)->count());

        // 2. Create pipeline stage and deal
        PipelineStage::create([
            'tenant_id' => $this->tenant->id,
            'key' => 'lead',
            'name' => 'Lead Inbox',
            'color' => 'bg-zinc-100',
            'sort_order' => 1,
        ]);
        PipelineStage::create([
            'tenant_id' => $this->tenant->id,
            'key' => 'won',
            'name' => 'Closed Won',
            'color' => 'bg-emerald-50',
            'sort_order' => 2,
        ]);

        $deal = Deal::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'title' => 'Big Enterprise Deal',
            'amount' => 5000,
            'stage' => 'lead',
            'pipeline_stage_order' => 1,
        ]);

        // 3. Move deal stage via API to 'won'
        $response = $this->actingAs($this->user)->putJson('/api/deals/stages', [
            'deal_id' => $deal->id,
            'stage' => 'won',
            'pipeline_stage_order' => 1,
        ]);

        $response->assertStatus(200);
        $this->assertEquals(1, FlowExecution::where('flow_version_id', $dealFlow->current_published_version_id)->count());
    }

    /**
     * Test 6: Inbound Webhook trigger only fires on POST /webhooks/flows/{id}, never on inbound messages.
     */
    public function test_webhook_trigger_isolation(): void
    {
        $webhookFlow = $this->createPublishedFlow(
            'Third Party Webhook Flow',
            'webhook_trigger',
            [
                'variable_mappings' => [
                    ['jsonPath' => 'customer.email', 'variableName' => 'lead_email'],
                    ['jsonPath' => 'order.total', 'variableName' => 'order_total'],
                ],
            ]
        );

        // 1. Inbound message must NOT trigger webhook flow
        $msg = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'Webhook test message',
        ]);

        $handled = app(FlowTriggerService::class)->handleInboundMessage($msg, $this->conversation, $this->connection, $this->contact);
        $this->assertFalse($handled);
        $this->assertEquals(0, FlowExecution::where('flow_version_id', $webhookFlow->current_published_version_id)->count());

        // 2. Calling webhook route POST /webhooks/flows/{id}
        $response = $this->postJson("/api/webhooks/flows/{$webhookFlow->id}", [
            'first_name' => 'Charlie',
            'email' => 'charlie@external.test',
            'customer' => ['email' => 'charlie@external.test'],
            'order' => ['total' => '250.00'],
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertEquals(1, FlowExecution::where('flow_version_id', $webhookFlow->current_published_version_id)->count());
        $execution = FlowExecution::where('flow_version_id', $webhookFlow->current_published_version_id)->first();
        $this->assertEquals('250.00', $execution->context['variables']['order_total'] ?? null);
    }

    /**
     * Test 7: Manual and Outbound Campaign triggers never fire on inbound messages.
     */
    public function test_manual_and_campaign_triggers_never_fire_on_inbound_messages(): void
    {
        $manualFlow = $this->createPublishedFlow(
            'Manual Agent Flow',
            'manual',
            []
        );

        $campaignFlow = $this->createPublishedFlow(
            'Outbound Campaign Flow',
            'outbound_campaign',
            []
        );

        $msg = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'body' => 'Hello campaign and manual test',
        ]);

        $handled = app(FlowTriggerService::class)->handleInboundMessage($msg, $this->conversation, $this->connection, $this->contact);
        $this->assertFalse($handled);

        $this->assertEquals(0, FlowExecution::where('flow_version_id', $manualFlow->current_published_version_id)->count());
        $this->assertEquals(0, FlowExecution::where('flow_version_id', $campaignFlow->current_published_version_id)->count());
    }
}
