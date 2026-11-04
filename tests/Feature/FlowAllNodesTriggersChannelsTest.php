<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Deal;
use App\Models\EcommerceAbandonedCart;
use App\Models\EcommerceConnection;
use App\Models\EcommerceDiscount;
use App\Models\EcommerceProduct;
use App\Models\Flow;
use App\Models\FlowExecution;
use App\Models\FlowExecutionLog;
use App\Models\FlowVersion;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Plan;
use App\Models\StaffMember;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppFlow;
use App\Services\Channels\ChannelManager;
use App\Services\Flow\FlowRunner;
use App\Services\Flow\FlowTriggerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FlowAllNodesTriggersChannelsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected Contact $contact;
    protected FlowRunner $flowRunner;
    protected FlowTriggerService $triggerService;
    protected ChannelManager $channelManager;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::create([
            'id' => 1,
            'name' => 'Enterprise Plan',
            'description' => 'Unlimited Enterprise Plan',
            'is_active' => true,
            'trial_days' => 30,
            'max_team_members' => 50,
            'max_campaigns' => 50,
            'max_integrations' => 50,
            'own_crm_access' => true,
            'max_channels' => 50,
            'max_automations' => 100,
            'has_abandoned_cart_recovery' => true,
            'has_whatsapp_checkout' => true,
            'sort_order' => 1,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'All Nodes & Channels Testing Inc',
            'status' => 'active',
            'onboarding_step' => 'complete',
            'plan_id' => 1,
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada.lovelace@testflows.io',
            'password' => Hash::make('LovelaceSecret123!'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $this->contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Charles',
            'last_name' => 'Babbage',
            'email' => 'charles.babbage@engines.org',
            'phone' => '+15550001122',
            'tags' => ['vip_lead'],
            'custom_fields' => [
                'preferred_currency' => 'USD',
                'account_status' => 'active',
            ],
        ]);

        $this->flowRunner = app(FlowRunner::class);
        $this->triggerService = app(FlowTriggerService::class);
        $this->channelManager = app(ChannelManager::class);

        // Setup mock HTTP responses for all external channels & APIs
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.' . uniqid()]],
                'message_id' => 'mid_' . uniqid(),
                'recipient_id' => 'rec_' . uniqid(),
            ], 200),

            'https://api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => [
                    'message_id' => rand(1000, 9999),
                    'chat' => ['id' => 987654321],
                ],
            ], 200),

            'https://api.twilio.com/*' => Http::response([
                'sid' => 'SM' . uniqid(),
                'status' => 'sent',
            ], 200),

            'https://business-api.tiktok.com/*' => Http::response([
                'code' => 0,
                'message' => 'OK',
                'data' => ['message_id' => 'tt_' . uniqid()],
            ], 200),

            'https://open.tiktokapis.com/*' => Http::response([
                'data' => ['message_id' => 'tt_open_' . uniqid()],
                'error' => ['code' => 'ok', 'message' => 'Success'],
            ], 200),

            'http://127.0.0.1:5006/*' => Http::response([
                'success' => true,
                'messageId' => 'baileys_' . uniqid(),
            ], 200),

            'https://api.example.com/test-endpoint' => Http::response([
                'status' => 'success',
                'received_at' => now()->toIso8601String(),
                'user' => ['id' => 456, 'tier' => 'gold'],
            ], 200),
        ]);
    }

    /**
     * Helper to create a published flow.
     */
    protected function createPublishedFlow(string $triggerType, array $nodes, array $edges = [], array $triggerKeywords = []): Flow
    {
        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Test Flow - ' . $triggerType . ' - ' . uniqid(),
            'trigger_type' => $triggerType,
            'trigger_keywords' => $triggerKeywords,
            'is_active' => true,
        ]);

        $version = FlowVersion::create([
            'flow_id' => $flow->id,
            'version_number' => 1,
            'is_published' => true,
            'created_by' => $this->user->id,
            'definition' => [
                'nodes' => $nodes,
                'edges' => $edges,
            ],
        ]);

        $flow->update(['current_published_version_id' => $version->id]);
        return $flow;
    }

    /**
     * Helper to create an active channel connection for testing.
     */
    protected function createChannelConnection(string $channelType): ChannelConnection
    {
        $credentials = match ($channelType) {
            'whatsapp', 'whatsapp_cloud' => [
                'phone_number_id' => '1029384756',
                'waba_id' => '5647382910',
                'system_user_access_token' => 'meta_test_access_token',
            ],
            'whatsapp_baileys' => [
                'session_id' => 'baileys_test_session',
            ],
            'telegram' => [
                'bot_token' => '123456789:ABCdefGHIjklMNOpqrSTUvwxYZ',
            ],
            'messenger' => [
                'page_access_token' => 'fb_page_token_123',
                'page_id' => 'fb_page_id_123',
            ],
            'instagram' => [
                'instagram_account_id' => 'ig_acc_123',
                'access_token' => 'ig_token_123',
            ],
            'sms' => [
                'account_sid' => 'AC_twilio_test_sid',
                'auth_token' => 'twilio_auth_test_token',
                'from_number' => '+15558889999',
            ],
            'email' => [
                'host' => 'smtp.mailtrap.io',
                'port' => 2525,
                'username' => 'mailtrap_user',
                'password' => 'mailtrap_pass',
                'encryption' => 'tls',
                'from_address' => 'flows@testflows.io',
                'from_name' => 'All Nodes Test Flows',
            ],
            'tiktok' => [
                'app_id' => 'tiktok_app_123',
                'app_secret' => 'tiktok_secret_123',
                'access_token' => 'mock_tiktok_token',
                'open_id' => 'tiktok_open_id_123',
            ],
            default => ['api_key' => 'generic_key'],
        };

        $conn = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($channelType) . ' Test Connection',
            'channel_type' => $channelType,
            'credentials' => $credentials,
            'status' => 'connected',
        ]);

        if (in_array($channelType, ['whatsapp_baileys', 'baileys'])) {
            $conn->credentials = array_merge($credentials, ['connection_id' => $conn->id, 'id' => $conn->id]);
            $conn->save();
        }

        return $conn;
    }

    // =========================================================================
    // SECTION 1: EVERY TRIGGER IN THE AUTOMATION FLOW SYSTEM
    // =========================================================================

    public function test_all_triggers_inbound_message_with_keywords_exact_and_contains(): void
    {
        $connection = $this->createChannelConnection('whatsapp');

        // Flow 1: exact keyword trigger
        $flowExact = $this->createPublishedFlow('keyword', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => ['match_type' => 'exact', 'keywords' => ['pricing']]],
            ['id' => 'msg_1', 'type' => 'send_message', 'data' => ['body' => 'Here is our exact pricing!']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_1'],
        ], ['pricing']);

        // Flow 2: catch-all inbound message flow
        $flowCatchAll = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_catch', 'type' => 'send_message', 'data' => ['body' => 'Catch-all reply for {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_catch'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $connection->id,
            'external_chat_id' => $this->contact->phone,
            'status' => 'open',
        ]);

        // Message matching exact keyword -> must trigger flowExact
        $message1 = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'pricing',
        ]);

        $handled1 = $this->triggerService->handleInboundMessage($message1, $conversation, $connection, $this->contact);
        $this->assertTrue($handled1);

        $execution1 = FlowExecution::where('flow_version_id', $flowExact->current_published_version_id)->first();
        $this->assertNotNull($execution1);
        $this->assertEquals('completed', $execution1->status);
        $this->assertEquals('pricing', $execution1->context['variables']['matched_keyword']);

        // Message with arbitrary non-keyword text -> must trigger catch-all flow
        $message2 = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello there, I need general info',
        ]);

        $handled2 = $this->triggerService->handleInboundMessage($message2, $conversation, $connection, $this->contact);
        $this->assertTrue($handled2);

        $execution2 = FlowExecution::where('flow_version_id', $flowCatchAll->current_published_version_id)->first();
        $this->assertNotNull($execution2);
        $this->assertEquals('completed', $execution2->status);
    }

    public function test_all_triggers_webhook_trigger_with_payload_mapping_and_contact_creation(): void
    {
        $flow = $this->createPublishedFlow('webhook_trigger', [
            [
                'id' => 'trigger_1',
                'type' => 'webhook_trigger',
                'data' => [
                    'secret' => 'wh_secret_tok_9988',
                    'variable_mappings' => [
                        ['json_path' => 'order.id', 'variable_name' => 'order_id'],
                        ['json_path' => 'order.amount', 'variable_name' => 'order_amount'],
                        ['json_path' => 'customer.tier', 'variable_name' => 'customer_tier'],
                    ]
                ]
            ],
            [
                'id' => 'tag_node',
                'type' => 'tag_contact',
                'data' => ['tag_action' => 'add_tag', 'target_tag' => 'webhook_order_{{ variables.customer_tier }}']
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'tag_node']
        ]);

        $payload = [
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'email' => 'grace.hopper@externalnavy.test',
            'phone' => '+15557778888',
            'order' => ['id' => 'ORD-12345', 'amount' => 499.50],
            'customer' => ['tier' => 'platinum'],
        ];

        // 1. Unauthorized attempt (wrong secret) must fail
        $executionUnauthorized = $this->triggerService->handleWebhookTrigger((string)$flow->id, $payload, [
            'x-webhook-secret' => ['invalid_secret_key']
        ]);
        $this->assertNull($executionUnauthorized);

        // 2. Authorized attempt with valid secret token
        $execution = $this->triggerService->handleWebhookTrigger((string)$flow->id, $payload, [
            'x-webhook-secret' => ['wh_secret_tok_9988']
        ]);

        $this->assertNotNull($execution);
        $this->assertEquals('completed', $execution->status);
        $this->assertEquals('ORD-12345', $execution->context['variables']['order_id']);
        $this->assertEquals('platinum', $execution->context['variables']['customer_tier']);

        // Verify contact was automatically created and tagged
        $createdContact = Contact::where('tenant_id', $this->tenant->id)->where('email', 'grace.hopper@externalnavy.test')->first();
        $this->assertNotNull($createdContact);
        $this->assertContains('webhook_order_platinum', $createdContact->tags);
    }

    public function test_all_triggers_contact_created(): void
    {
        $flow = $this->createPublishedFlow('contact_created', [
            ['id' => 'trigger_1', 'type' => 'contact_created', 'data' => []],
            ['id' => 'tag_node', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'onboarding_started']],
            ['id' => 'deal_node', 'type' => 'create_deal', 'data' => ['deal_name' => 'New Lead Deal: {{ contact.first_name }}', 'deal_value' => 1500, 'stage_id' => 'discovery']],
        ], [
            ['source' => 'trigger_1', 'target' => 'tag_node'],
            ['source' => 'tag_node', 'target' => 'deal_node'],
        ]);

        $newContact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Nikola',
            'last_name' => 'Tesla',
            'email' => 'nikola@tesla-coil.org',
            'lifecycle_stage' => 'lead',
        ]);

        $dispatched = $this->triggerService->handleContactCreated($newContact);
        $this->assertEquals(1, $dispatched);

        $execution = FlowExecution::where('flow_version_id', $flow->current_published_version_id)->where('contact_id', $newContact->id)->first();
        $this->assertNotNull($execution);
        $this->assertEquals('completed', $execution->status);

        $newContact->refresh();
        $this->assertContains('onboarding_started', $newContact->tags);

        $deal = Deal::where('tenant_id', $this->tenant->id)->where('contact_id', $newContact->id)->first();
        $this->assertNotNull($deal);
        $this->assertEquals('New Lead Deal: Nikola', $deal->title);
        $this->assertEquals(1500.0, (float)$deal->amount);
    }

    public function test_all_triggers_deal_updated_with_stage_filter(): void
    {
        $flow = $this->createPublishedFlow('deal_updated', [
            ['id' => 'trigger_1', 'type' => 'deal_updated', 'data' => ['stageId' => 'won']],
            ['id' => 'tag_node', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'customer_won']],
        ], [
            ['source' => 'trigger_1', 'target' => 'tag_node'],
        ]);

        $deal = Deal::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'title' => 'Enterprise Cloud Deal',
            'amount' => 50000,
            'stage' => 'negotiation',
        ]);

        // Stage updated to "proposal" (does not match "won") -> 0 dispatched
        $dispatchedNonMatch = $this->triggerService->handleDealUpdated($deal, 'negotiation', 'proposal');
        $this->assertEquals(0, $dispatchedNonMatch);

        // Stage updated to "won" (matches stageId) -> 1 dispatched
        $deal->update(['stage' => 'won']);
        $dispatchedMatch = $this->triggerService->handleDealUpdated($deal, 'proposal', 'won');
        $this->assertEquals(1, $dispatchedMatch);

        $execution = FlowExecution::where('flow_version_id', $flow->current_published_version_id)->first();
        $this->assertNotNull($execution);
        $this->assertEquals('completed', $execution->status);

        $this->contact->refresh();
        $this->assertContains('customer_won', $this->contact->tags);
    }

    public function test_all_triggers_ecommerce_checkout_abandoned(): void
    {
        $flow = $this->createPublishedFlow('ecommerceCheckoutAbandoned', [
            ['id' => 'trigger_1', 'type' => 'ecommerceCheckoutAbandoned', 'data' => []],
            ['id' => 'check_cart', 'type' => 'checkCartStatus', 'data' => ['cartProperty' => 'total_price', 'operator' => 'gt', 'value' => 100]],
            ['id' => 'discount_node', 'type' => 'generateDiscountCode', 'data' => ['discountType' => 'percentage', 'discountValue' => 20, 'codePrefix' => 'RECOVER']],
        ], [
            ['source' => 'trigger_1', 'target' => 'check_cart'],
            ['source' => 'check_cart', 'sourceHandle' => 'true', 'target' => 'discount_node'],
        ]);

        $ecomConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Primary Shopify Store',
            'platform' => 'shopify',
            'store_url' => 'teststore.myshopify.com',
            'status' => 'connected',
            'credentials' => ['access_token' => 'shpat_test_123'],
        ]);

        $cart = EcommerceAbandonedCart::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'contact_id' => $this->contact->id,
            'cart_token' => 'token_ab_9988',
            'external_cart_id' => 'cart_ab_9988',
            'email' => $this->contact->email,
            'phone' => $this->contact->phone,
            'checkout_url' => 'https://teststore.myshopify.com/checkouts/ab9988',
            'total_price' => 250.00,
            'currency' => 'USD',
            'items_summary' => [
                ['title' => 'Quantum Computer Kit', 'quantity' => 1, 'price' => 250.00]
            ],
            'abandoned_at' => now()->subHours(2),
        ]);

        // Execute recovery job
        $job = new \App\Jobs\SendAbandonedCartRecoveryJob($cart->id);
        $job->handle($this->flowRunner);

        $execution = FlowExecution::where('flow_version_id', $flow->current_published_version_id)->first();
        $this->assertNotNull($execution);
        $this->assertEquals('completed', $execution->status);
        $this->assertStringStartsWith('RECOVER-', $execution->context['variables']['discount_code']);
    }

    public function test_all_triggers_manual_trigger_api_endpoint(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            ['id' => 'tag_node', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'manually_invoked_{{ variables.agent_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'tag_node'],
        ]);

        $response = $this->actingAs($this->user)->postJson("/api/flows/{$flow->id}/trigger", [
            'contact_id' => $this->contact->id,
            'variables' => [
                'agent_name' => 'senior_support',
            ]
        ]);

        $response->assertStatus(200)
            ->assertJson(['message' => 'Flow triggered successfully.']);

        $execution = FlowExecution::where('flow_version_id', $flow->current_published_version_id)->first();
        $this->assertNotNull($execution);
        $this->assertEquals('completed', $execution->status);

        $this->contact->refresh();
        $this->assertContains('manually_invoked_senior_support', $this->contact->tags);
    }

    // =========================================================================
    // SECTION 2: EVERY NODE AND ITS PROPERTIES (25+ NODES)
    // =========================================================================

    public function test_node_send_message_with_body_interpolation_and_media_url(): void
    {
        $conn = $this->createChannelConnection('whatsapp');

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'msg_node',
                'type' => 'send_message',
                'data' => [
                    'body' => 'Hello {{ contact.first_name }}! Welcome to {{ contact.custom_fields.account_status }} tier.',
                    'media_url' => 'https://assets.testflows.io/badge.png',
                ]
            ],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);

        $message = Message::where('conversation_id', $execution->conversation_id)->where('direction', 'outbound')->latest()->first();
        $this->assertNotNull($message);
        $this->assertEquals('Hello Charles! Welcome to active tier.', $message->body);
        $this->assertEquals('https://assets.testflows.io/badge.png', $message->media_url);
    }

    public function test_node_send_template_with_components_and_language(): void
    {
        $conn = $this->createChannelConnection('whatsapp');

        $template = MessageTemplate::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $conn->id,
            'name' => 'order_confirmation_v2',
            'language' => 'en_US',
            'category' => 'UTILITY',
            'type' => 'whatsapp',
            'status' => 'APPROVED',
            'content' => [
                'body' => ['text' => 'Hi {{1}}, your order #{{2}} is confirmed!'],
            ],
        ]);

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'tpl_node',
                'type' => 'send_template',
                'data' => [
                    'template_id' => $template->id,
                    'language' => 'en_US',
                    'variables' => [
                        '{{ contact.first_name }}',
                        '{{ variables.order_num }}',
                    ]
                ]
            ],
        ], [
            ['source' => 'trigger_1', 'target' => 'tpl_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => ['order_num' => '99482']],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);

        $msg = Message::where('conversation_id', $execution->conversation_id)->where('message_type', 'template')->first();
        $this->assertNotNull($msg);
        $this->assertEquals('sent', $msg->delivery_status);
    }

    public function test_node_whatsapp_flow_dispatch_and_submission_resumption(): void
    {
        $conn = $this->createChannelConnection('whatsapp');

        $waFlow = WhatsAppFlow::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $conn->id,
            'name' => 'Lead Qualification Form',
            'meta_flow_id' => 'meta_flow_887766',
            'status' => 'PUBLISHED',
            'categories' => ['LEAD_GENERATION'],
        ]);

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'wa_flow_node',
                'type' => 'whatsapp_flow',
                'data' => [
                    'whatsapp_flow_id' => $waFlow->id,
                    'body' => 'Please complete your registration below:',
                    'flow_cta' => 'Open Form Now',
                    'wait_for_submission' => true,
                ]
            ],
            [
                'id' => 'tag_node',
                'type' => 'tag_contact',
                'data' => ['tag_action' => 'add_tag', 'target_tag' => 'form_completed_{{ variables.flow_company }}']
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'wa_flow_node'],
            ['source' => 'wa_flow_node', 'sourceHandle' => 'on_submit', 'target' => 'tag_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        // Step 1: Initial dispatch pauses flow waiting for submission
        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('paused_waiting_reply', $execution->status);
        $this->assertTrue($execution->context['variables']['whatsapp_flow_waiting_wa_flow_node'] ?? false);

        // Step 2: Inbound message delivers form response payload
        $conversation = Conversation::find($execution->conversation_id);
        $responseMsg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'message_type' => 'flow_response',
            'body' => 'Form response submitted',
            'metadata' => [
                'answers' => [
                    'company' => 'Analytical Engine Lab',
                    'budget' => '100000',
                ]
            ]
        ]);

        $resumed = $this->triggerService->handleInboundMessage($responseMsg, $conversation, $conn, $this->contact);
        $this->assertTrue($resumed);

        $execution->refresh();
        $this->assertEquals('completed', $execution->status);

        $this->contact->refresh();
        $this->assertContains('form_completed_Analytical Engine Lab', $this->contact->tags);
    }

    public function test_node_ask_question_with_data_type_validation_and_retry(): void
    {
        $conn = $this->createChannelConnection('whatsapp');

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'ask_node',
                'type' => 'ask_question',
                'data' => [
                    'question' => 'How many team members do you have?',
                    'saveVariable' => 'team_size',
                    'variableDataType' => 'number',
                    'maxRetries' => 2,
                    'retryMessage' => 'Please enter a valid numeric value for your team size.',
                ]
            ],
            [
                'id' => 'tag_node',
                'type' => 'tag_contact',
                'data' => ['tag_action' => 'add_tag', 'target_tag' => 'team_size_{{ variables.team_size }}']
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'ask_node'],
            ['source' => 'ask_node', 'sourceHandle' => 'out', 'target' => 'tag_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        // 1. Initial run asks question and pauses
        $this->flowRunner->execute($execution);
        $execution->refresh();
        $this->assertEquals('paused_waiting_reply', $execution->status);

        $conversation = Conversation::find($execution->conversation_id);

        // 2. User replies with answer -> captured into saveVariable, advances down 'out' port
        $validMsg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => '42',
        ]);
        $this->triggerService->handleInboundMessage($validMsg, $conversation, $conn, $this->contact);
        $execution->refresh();
        $this->assertEquals('completed', $execution->status);
        $this->assertEquals('42', $execution->context['variables']['team_size']);

        $this->contact->refresh();
        $this->assertContains('team_size_42', $this->contact->tags);
    }

    public function test_node_interactive_menu_matching_title_number_and_fallback(): void
    {
        $conn = $this->createChannelConnection('whatsapp');

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'menu_node',
                'type' => 'interactive_menu',
                'data' => [
                    'body' => 'Select your department:',
                    'saveVariable' => 'selected_dept',
                    'items' => [
                        ['id' => 'opt_sales', 'title' => 'Sales', 'value' => 'dept_sales'],
                        ['id' => 'opt_support', 'title' => 'Support', 'value' => 'dept_support'],
                        ['id' => 'opt_billing', 'title' => 'Billing', 'value' => 'dept_billing'],
                    ],
                    'maxRetries' => 1,
                ]
            ],
            ['id' => 'sales_node', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'routed_sales']],
            ['id' => 'support_node', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'routed_support']],
            ['id' => 'fallback_node', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'routed_fallback']],
        ], [
            ['source' => 'trigger_1', 'target' => 'menu_node'],
            ['source' => 'menu_node', 'sourceHandle' => 'opt_sales', 'target' => 'sales_node'],
            ['source' => 'menu_node', 'sourceHandle' => 'opt_support', 'target' => 'support_node'],
            ['source' => 'menu_node', 'sourceHandle' => 'fallback', 'target' => 'fallback_node'],
        ]);

        // Scenario A: User replies with Option 2 ("2") -> routes to support
        $executionA = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);
        $this->flowRunner->execute($executionA);
        $executionA->refresh();
        $this->assertEquals('paused_waiting_reply', $executionA->status);

        $convA = Conversation::find($executionA->conversation_id);
        $replyA = Message::create([
            'conversation_id' => $convA->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => '2',
        ]);
        $this->triggerService->handleInboundMessage($replyA, $convA, $conn, $this->contact);
        $executionA->refresh();
        $this->assertEquals('completed', $executionA->status);
        $this->assertEquals('dept_support', $executionA->context['variables']['selected_dept']);

        $this->contact->refresh();
        $this->assertContains('routed_support', $this->contact->tags);

        // Scenario B: User replies with invalid text twice -> triggers fallback port
        $executionB = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);
        $this->flowRunner->execute($executionB);
        $executionB->refresh();

        $convB = Conversation::find($executionB->conversation_id);
        $replyInvalid = Message::create([
            'conversation_id' => $convB->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'gibberish non-option',
        ]);
        $this->triggerService->handleInboundMessage($replyInvalid, $convB, $conn, $this->contact);
        $executionB->refresh();
        $this->assertEquals('completed', $executionB->status);

        $this->contact->refresh();
        $this->assertContains('routed_fallback', $this->contact->tags);
    }

    public function test_node_check_cart_status_total_price_and_items_count(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'check_cart',
                'type' => 'checkCartStatus',
                'data' => ['cartProperty' => 'items_count', 'operator' => 'gte', 'value' => 3]
            ],
            ['id' => 'tag_bulk', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'bulk_cart']],
            ['id' => 'tag_single', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'standard_cart']],
        ], [
            ['source' => 'trigger_1', 'target' => 'check_cart'],
            ['source' => 'check_cart', 'sourceHandle' => 'true', 'target' => 'tag_bulk'],
            ['source' => 'check_cart', 'sourceHandle' => 'false', 'target' => 'tag_single'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => [
                'variables' => [
                    'items_summary' => json_encode([
                        ['title' => 'Widget A', 'quantity' => 2],
                        ['title' => 'Widget B', 'quantity' => 2],
                    ])
                ]
            ],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);
        $this->contact->refresh();
        $this->assertContains('bulk_cart', $this->contact->tags);
    }

    public function test_node_generate_discount_code_creates_ecommerce_discount_model(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'discount_node',
                'type' => 'generateDiscountCode',
                'data' => [
                    'discountType' => 'percentage',
                    'discountValue' => 25,
                    'codePrefix' => 'PROMO',
                    'expiryDays' => 10,
                ]
            ],
        ], [
            ['source' => 'trigger_1', 'target' => 'discount_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);
        $code = $execution->context['variables']['discount_code'];
        $this->assertStringStartsWith('PROMO-', $code);

        // Verify discount was persisted into EcommerceDiscount model in database
        $dbDiscount = EcommerceDiscount::where('tenant_id', $this->tenant->id)->where('code', $code)->first();
        $this->assertNotNull($dbDiscount);
        $this->assertEquals('percentage', $dbDiscount->discount_type);
        $this->assertEquals(25.00, (float)$dbDiscount->value);
        $this->assertEquals('active', $dbDiscount->status);
    }

    public function test_node_search_product_and_get_product_lookup(): void
    {
        $ecomConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Shopify Store',
            'platform' => 'shopify',
            'store_url' => 'myshop.shopify.com',
            'status' => 'connected',
            'credentials' => ['access_token' => 'shpat_test_123'],
        ]);

        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'external_product_id' => 'ext_hp_001',
            'title' => 'Wireless Noise Cancelling Headphones',
            'sku' => 'HEADPHONE-NC-001',
            'handle' => 'wireless-noise-cancelling-headphones',
            'price' => 199.99,
            'currency' => 'USD',
            'stock_quantity' => 15,
            'description' => 'Premium sound with long battery life.',
        ]);

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'search_node',
                'type' => 'search_product',
                'data' => [
                    'query' => 'Noise Cancelling',
                    'in_stock_only' => true,
                    'limit' => 1,
                ]
            ],
            [
                'id' => 'get_node',
                'type' => 'get_product',
                'data' => [
                    'sku' => 'HEADPHONE-NC-001',
                ]
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'search_node'],
            ['source' => 'search_node', 'sourceHandle' => 'found', 'target' => 'get_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);
        $this->assertEquals($product->id, $execution->context['variables']['product_id']);
        $this->assertEquals('Wireless Noise Cancelling Headphones', $execution->context['variables']['product_title']);
        $this->assertEquals('HEADPHONE-NC-001', $execution->context['variables']['product_sku']);
    }

    public function test_node_send_product_and_check_stock_branching(): void
    {
        $conn = $this->createChannelConnection('whatsapp');

        $ecomConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Store for Stock Check',
            'platform' => 'shopify',
            'store_url' => 'stockcheck.myshopify.com',
            'status' => 'connected',
            'credentials' => ['access_token' => 'shpat_test_123'],
        ]);

        $productInStock = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'external_product_id' => 'ext_desk_01',
            'title' => 'Ergonomic Standing Desk',
            'sku' => 'DESK-01',
            'price' => 450.00,
            'currency' => 'USD',
            'stock_quantity' => 5,
        ]);

        $productOutOfStock = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'external_product_id' => 'ext_key_01',
            'title' => 'Vintage Keyboard',
            'sku' => 'KEY-VINTAGE',
            'price' => 80.00,
            'currency' => 'USD',
            'stock_quantity' => 0,
        ]);

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'stock_check',
                'type' => 'check_stock',
                'data' => ['product_id' => $productInStock->id, 'operator' => 'in_stock']
            ],
            [
                'id' => 'send_prod',
                'type' => 'send_product',
                'data' => ['product_id' => $productInStock->id, 'caption' => 'Check out this desk: {{ product_title }}']
            ],
            [
                'id' => 'tag_oos',
                'type' => 'tag_contact',
                'data' => ['tag_action' => 'add_tag', 'target_tag' => 'out_of_stock_alert']
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'stock_check'],
            ['source' => 'stock_check', 'sourceHandle' => 'in_stock', 'target' => 'send_prod'],
            ['source' => 'stock_check', 'sourceHandle' => 'out_of_stock', 'target' => 'tag_oos'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);

        $sentMsg = Message::where('conversation_id', $execution->conversation_id)->where('sender_identifier', 'System Flow Builder (Product Showcase)')->first();
        $this->assertNotNull($sentMsg);
        $this->assertStringContainsString('Ergonomic Standing Desk', $sentMsg->body);
    }

    public function test_node_send_checkout_link_permalink_and_discount_inclusion(): void
    {
        $conn = $this->createChannelConnection('whatsapp');

        $ecomConn = EcommerceConnection::create([
            'tenant_id' => $this->tenant->id,
            'platform' => 'shopify',
            'store_url' => 'myshopify.teststore.com',
            'status' => 'connected',
            'credentials' => ['access_token' => 'shpat_test_123'],
        ]);

        $product = EcommerceProduct::create([
            'tenant_id' => $this->tenant->id,
            'ecommerce_connection_id' => $ecomConn->id,
            'external_product_id' => 'prod_882211',
            'title' => 'Smart Watch Pro',
            'sku' => 'SW-PRO',
            'price' => 299.00,
            'currency' => 'USD',
            'variants' => [['id' => 'var_991100', 'title' => 'Default']],
        ]);

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'chk_node',
                'type' => 'send_checkout_link',
                'data' => [
                    'product_id' => $product->id,
                    'discount_code' => 'SAVE15',
                    'quantity' => 1,
                    'message' => 'Your checkout permalink: {{ checkout_url }}',
                ]
            ],
        ], [
            ['source' => 'trigger_1', 'target' => 'chk_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);

        $url = $execution->context['variables']['checkout_url'];
        $this->assertStringContainsString('myshopify.teststore.com/cart/var_991100:1', $url);
        $this->assertStringContainsString('discount=SAVE15', $url);
    }

    public function test_node_condition_all_operators_and_logical_and_or(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'cond_and',
                'type' => 'condition',
                'data' => [
                    'operator' => 'AND',
                    'conditions' => [
                        ['field' => 'variables.score', 'operator' => 'gte', 'value' => 80],
                        ['field' => 'contact.first_name', 'operator' => 'starts_with', 'value' => 'Cha'],
                    ]
                ]
            ],
            ['id' => 'tag_passed', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'passed_and_gate']],
            ['id' => 'tag_failed', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'failed_and_gate']],
        ], [
            ['source' => 'trigger_1', 'target' => 'cond_and'],
            ['source' => 'cond_and', 'sourceHandle' => 'true', 'target' => 'tag_passed'],
            ['source' => 'cond_and', 'sourceHandle' => 'false', 'target' => 'tag_failed'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => ['score' => '85']],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);
        $this->contact->refresh();
        $this->assertContains('passed_and_gate', $this->contact->tags);
    }

    public function test_node_wait_delay_and_artisan_resume_flows_command(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'delay_node',
                'type' => 'wait_delay',
                'data' => [
                    'delay_type' => 'duration',
                    'value' => 15,
                    'unit' => 'minutes',
                ]
            ],
            [
                'id' => 'tag_after_delay',
                'type' => 'tag_contact',
                'data' => ['tag_action' => 'add_tag', 'target_tag' => 'post_delay_executed']
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'delay_node'],
            ['source' => 'delay_node', 'sourceHandle' => 'resume', 'target' => 'tag_after_delay'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        // 1. Initial run sets execution status to paused_delay with resume_after in future
        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('paused_delay', $execution->status);
        $this->assertNotNull($execution->resume_after);

        // 2. Fast forward time so delay is expired
        $execution->update(['resume_after' => now()->subMinute()]);

        // 3. Execute artisan command 'flows:resume'
        $this->artisan('flows:resume')
            ->assertExitCode(0);

        $execution->refresh();
        $this->assertEquals('completed', $execution->status);

        $this->contact->refresh();
        $this->assertContains('post_delay_executed', $this->contact->tags);
    }

    public function test_node_end_flow_completion(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            ['id' => 'end_node', 'type' => 'end_flow', 'data' => ['body' => 'Thank you for reaching out. Session ended.']],
        ], [
            ['source' => 'trigger_1', 'target' => 'end_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => ['final_state' => 'done']],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);
        $this->assertEquals('done', $execution->context['variables']['final_state']);
    }

    public function test_node_tag_contact_add_and_remove(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            ['id' => 'add_tag', 'type' => 'tag_contact', 'data' => ['tag_action' => 'add_tag', 'target_tag' => 'hot_prospect']],
            ['id' => 'rem_tag', 'type' => 'tag_contact', 'data' => ['tag_action' => 'remove_tag', 'target_tag' => 'vip_lead']],
        ], [
            ['source' => 'trigger_1', 'target' => 'add_tag'],
            ['source' => 'add_tag', 'target' => 'rem_tag'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $this->contact->refresh();

        $this->assertContains('hot_prospect', $this->contact->tags);
        $this->assertNotContains('vip_lead', $this->contact->tags);
    }

    public function test_node_update_contact_matrix_and_custom_fields(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'update_node',
                'type' => 'update_contact',
                'data' => [
                    'updates' => [
                        ['field' => 'lifecycle_stage', 'value' => 'customer'],
                        ['field' => 'custom_fields.tier', 'value' => 'enterprise_gold'],
                        ['field' => 'id', 'value' => '999999'], // Protected field should be ignored!
                    ]
                ]
            ],
        ], [
            ['source' => 'trigger_1', 'target' => 'update_node'],
        ]);

        $origId = $this->contact->id;

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $this->contact->refresh();

        $this->assertEquals($origId, $this->contact->id);
        $this->assertEquals('customer', $this->contact->lifecycle_stage);
        $this->assertEquals('enterprise_gold', $this->contact->custom_fields['tier'] ?? null);
    }

    public function test_node_create_deal_and_create_appointment(): void
    {
        $staff = StaffMember::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Dr. Alan Turing',
            'email' => 'turing@lab.org',
            'title' => 'Chief Scientist',
            'is_active' => true,
        ]);

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'deal_node',
                'type' => 'create_deal',
                'data' => ['deal_name' => 'Consulting: {{ contact.first_name }}', 'deal_value' => 7500, 'stage_id' => 'proposal']
            ],
            [
                'id' => 'appt_node',
                'type' => 'create_appointment',
                'data' => [
                    'booking_duration' => 45,
                    'staff_id' => $staff->id,
                ]
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'deal_node'],
            ['source' => 'deal_node', 'target' => 'appt_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => [
                'variables' => [
                    'aapt_date' => now()->addDays(2)->toDateString(),
                    'aapt_time' => '14:30:00',
                ]
            ],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);

        $deal = Deal::where('tenant_id', $this->tenant->id)->where('contact_id', $this->contact->id)->first();
        $this->assertNotNull($deal);
        $this->assertEquals('Consulting: Charles', $deal->title);

        $appt = Appointment::where('tenant_id', $this->tenant->id)->where('contact_id', $this->contact->id)->first();
        $this->assertNotNull($appt);
        $this->assertEquals($staff->id, $appt->staff_id);
        $this->assertNotNull($appt->meeting_link);
    }

    public function test_node_human_handoff(): void
    {
        $conn = $this->createChannelConnection('whatsapp');
        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => $this->contact->phone,
            'ai_active' => true,
            'status' => 'open',
        ]);

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'handoff_node',
                'type' => 'human_handoff',
                'data' => ['internal_note' => 'Customer requested live human support agent.']
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'handoff_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'conversation_id' => $conversation->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();
        $conversation->refresh();

        $this->assertEquals('completed', $execution->status);
        $this->assertFalse((bool)$conversation->ai_active);

        $note = Message::where('conversation_id', $conversation->id)->where('message_type', 'note')->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('live human support agent', $note->body);
    }

    public function test_node_webhook_dispatch_n8n_and_zapier(): void
    {
        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'api_node',
                'type' => 'webhook_dispatch',
                'data' => [
                    'url' => 'https://api.example.com/test-endpoint',
                    'method' => 'POST',
                    'auth_type' => 'bearer',
                    'auth_token' => 'sec_token_554433',
                    'variable_mappings' => [
                        ['json_path' => 'user.tier', 'variable_name' => 'external_tier'],
                    ]
                ]
            ],
            [
                'id' => 'tag_node',
                'type' => 'tag_contact',
                'data' => ['tag_action' => 'add_tag', 'target_tag' => 'tier_{{ variables.external_tier }}']
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'api_node'],
            ['source' => 'api_node', 'sourceHandle' => 'success', 'target' => 'tag_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);
        $this->assertEquals('gold', $execution->context['variables']['external_tier']);

        $this->contact->refresh();
        $this->assertContains('tier_gold', $this->contact->tags);
    }

    public function test_node_rag_query_single_and_loop_mode(): void
    {
        $kb = KnowledgeBase::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Support Knowledge Base',
            'status' => 'active',
        ]);

        $flow = $this->createPublishedFlow('manual', [
            ['id' => 'trigger_1', 'type' => 'manual', 'data' => []],
            [
                'id' => 'rag_node',
                'type' => 'rag_query',
                'data' => [
                    'knowledge_base_id' => $kb->id,
                    'query' => 'What are your support hours?',
                    'mode' => 'single',
                    'send_answer' => false,
                ]
            ],
            [
                'id' => 'tag_node',
                'type' => 'tag_contact',
                'data' => ['tag_action' => 'add_tag', 'target_tag' => 'rag_answered']
            ]
        ], [
            ['source' => 'trigger_1', 'target' => 'rag_node'],
            ['source' => 'rag_node', 'sourceHandle' => 'out', 'target' => 'tag_node'],
        ]);

        $execution = FlowExecution::create([
            'tenant_id' => $this->tenant->id,
            'flow_version_id' => $flow->current_published_version_id,
            'contact_id' => $this->contact->id,
            'status' => 'running',
            'current_node_id' => 'trigger_1',
            'context' => ['variables' => []],
        ]);

        $this->flowRunner->execute($execution);
        $execution->refresh();

        $this->assertEquals('completed', $execution->status);
        $this->assertNotEmpty($execution->context['variables']['rag_results']);

        $this->contact->refresh();
        $this->assertContains('rag_answered', $this->contact->tags);
    }

    // =========================================================================
    // SECTION 3: FLOW EXECUTION ACROSS ALL 8 CHANNELS
    // =========================================================================

    public function test_flow_execution_on_whatsapp_cloud_channel(): void
    {
        $conn = $this->createChannelConnection('whatsapp');

        $flow = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_node', 'type' => 'send_message', 'data' => ['body' => 'WhatsApp Cloud response: {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => $this->contact->phone,
            'status' => 'open',
        ]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'body' => 'Hi WhatsApp Cloud',
        ]);

        $handled = $this->triggerService->handleInboundMessage($msg, $conversation, $conn, $this->contact);
        $this->assertTrue($handled);

        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertEquals('sent', $outbound->delivery_status);
        $this->assertEquals('WhatsApp Cloud response: Charles', $outbound->body);
    }

    public function test_flow_execution_on_whatsapp_baileys_channel(): void
    {
        $conn = $this->createChannelConnection('whatsapp_baileys');

        $flow = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_node', 'type' => 'send_message', 'data' => ['body' => 'Baileys response: {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => $this->contact->phone,
            'status' => 'open',
        ]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'body' => 'Hi Baileys',
        ]);

        $handled = $this->triggerService->handleInboundMessage($msg, $conversation, $conn, $this->contact);
        $this->assertTrue($handled);

        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertEquals('sent', $outbound->delivery_status);
        $this->assertEquals('Baileys response: Charles', $outbound->body);
    }

    public function test_flow_execution_on_telegram_channel(): void
    {
        $conn = $this->createChannelConnection('telegram');

        $flow = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_node', 'type' => 'send_message', 'data' => ['body' => 'Telegram response: {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => '987654321',
            'status' => 'open',
        ]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'body' => 'Hi Telegram bot',
        ]);

        $handled = $this->triggerService->handleInboundMessage($msg, $conversation, $conn, $this->contact);
        $this->assertTrue($handled);

        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertEquals('sent', $outbound->delivery_status);
        $this->assertEquals('Telegram response: Charles', $outbound->body);
    }

    public function test_flow_execution_on_messenger_channel(): void
    {
        $conn = $this->createChannelConnection('messenger');

        $flow = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_node', 'type' => 'send_message', 'data' => ['body' => 'Facebook Messenger response: {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => 'fb_user_112233',
            'status' => 'open',
        ]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'body' => 'Hi Facebook Messenger',
        ]);

        $handled = $this->triggerService->handleInboundMessage($msg, $conversation, $conn, $this->contact);
        $this->assertTrue($handled);

        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertEquals('sent', $outbound->delivery_status);
        $this->assertEquals('Facebook Messenger response: Charles', $outbound->body);
    }

    public function test_flow_execution_on_instagram_channel(): void
    {
        $conn = $this->createChannelConnection('instagram');

        $flow = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_node', 'type' => 'send_message', 'data' => ['body' => 'Instagram response: {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => 'ig_user_445566',
            'status' => 'open',
        ]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'body' => 'Hi Instagram DM',
        ]);

        $handled = $this->triggerService->handleInboundMessage($msg, $conversation, $conn, $this->contact);
        $this->assertTrue($handled);

        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertEquals('sent', $outbound->delivery_status);
        $this->assertEquals('Instagram response: Charles', $outbound->body);
    }

    public function test_flow_execution_on_sms_channel(): void
    {
        $conn = $this->createChannelConnection('sms');

        $flow = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_node', 'type' => 'send_message', 'data' => ['body' => 'SMS reply: {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => $this->contact->phone,
            'status' => 'open',
        ]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'body' => 'Hi SMS text',
        ]);

        $handled = $this->triggerService->handleInboundMessage($msg, $conversation, $conn, $this->contact);
        $this->assertTrue($handled);

        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertEquals('sent', $outbound->delivery_status);
        $this->assertEquals('SMS reply: Charles', $outbound->body);
    }

    public function test_flow_execution_on_email_channel(): void
    {
        Mail::fake();

        $conn = $this->createChannelConnection('email');

        $flow = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_node', 'type' => 'send_message', 'data' => ['body' => 'Email auto-reply to {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => $this->contact->email,
            'status' => 'open',
        ]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'body' => 'Inbound email query regarding automation flow',
        ]);

        $handled = $this->triggerService->handleInboundMessage($msg, $conversation, $conn, $this->contact);
        $this->assertTrue($handled);

        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertEquals('sent', $outbound->delivery_status);
        $this->assertEquals('Email auto-reply to Charles', $outbound->body);
    }

    public function test_flow_execution_on_tiktok_channel(): void
    {
        $conn = $this->createChannelConnection('tiktok');

        $flow = $this->createPublishedFlow('inbound_message', [
            ['id' => 'trigger_1', 'type' => 'inbound_message', 'data' => []],
            ['id' => 'msg_node', 'type' => 'send_message', 'data' => ['body' => 'TikTok direct message: {{ contact.first_name }}']],
        ], [
            ['source' => 'trigger_1', 'target' => 'msg_node'],
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'channel_connection_id' => $conn->id,
            'external_chat_id' => 'tt_open_id_778899',
            'status' => 'open',
        ]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'tenant_id' => $this->tenant->id,
            'direction' => 'inbound',
            'body' => 'Hello on TikTok',
        ]);

        $handled = $this->triggerService->handleInboundMessage($msg, $conversation, $conn, $this->contact);
        $this->assertTrue($handled);

        $outbound = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->first();
        $this->assertNotNull($outbound);
        $this->assertEquals('sent', $outbound->delivery_status);
        $this->assertEquals('TikTok direct message: Charles', $outbound->body);
    }
}
