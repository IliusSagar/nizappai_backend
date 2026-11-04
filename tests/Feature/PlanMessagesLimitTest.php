<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Currency;
use App\Models\Message;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PlanLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlanMessagesLimitTest extends TestCase
{
    use RefreshDatabase;

    protected Plan $plan;
    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $connection;
    protected Contact $contact;
    protected Conversation $conversation;
    protected PlanLimitService $limitService;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.test_outbound_123']],
            ], 200),
            '*' => Http::response([], 200),
        ]);

        $this->limitService = app(PlanLimitService::class);

        $this->plan = Plan::create([
            'name' => 'Capped Starter Plan',
            'trial_days' => 14,
            'max_team_members' => 5,
            'max_campaigns' => 5,
            'max_integrations' => 5,
            'own_crm_access' => true,
            'max_channels' => 3,
            'max_automations' => 5,
            'flow_credits' => 50,
            'monthly_ai_tokens' => 50000,
            'monthly_messages_limit' => 2, // Capped to 2 outbound messages per month
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Test Corp',
            'plan_id' => $this->plan->id,
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@acme.test',
            'password' => bcrypt('password123'),
            'role' => 'admin',
        ]);

        $this->connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsApp Cloud Line',
            'status' => 'connected',
            'credentials' => [
                'phone_number_id' => '123456789',
                'system_user_access_token' => 'mock_token',
            ],
        ]);

        $this->contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'Customer',
            'phone' => '+15551234567',
        ]);

        $this->conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->connection->id,
            'contact_id' => $this->contact->id,
            'external_chat_id' => '+15551234567',
            'status' => 'open',
        ]);
    }

    public function test_unlimited_plan_allows_sending_messages_without_cap(): void
    {
        // Set plan to unlimited (-1)
        $this->plan->update(['monthly_messages_limit' => -1]);

        $check = $this->limitService->canSendOutboundMessage($this->tenant->fresh());
        $this->assertTrue($check['allowed']);
        $this->assertEquals(-1, $check['limit']);

        // Send a message
        $response = $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/send", [
            'body' => 'Hello unlimited customer!',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'body' => 'Hello unlimited customer!',
            'direction' => 'outbound',
        ]);
    }

    public function test_capped_plan_enforces_limit_and_blocks_further_outbound_messages(): void
    {
        // 1st message should succeed (cap is 2)
        $response1 = $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/send", [
            'body' => 'First message',
        ]);
        $response1->assertStatus(200);

        // 2nd message should succeed
        $response2 = $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/send", [
            'body' => 'Second message',
        ]);
        $response2->assertStatus(200);

        // 3rd message must be blocked with 403
        $response3 = $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/send", [
            'body' => 'Third message should fail',
        ]);

        $response3->assertStatus(403);
        $response3->assertJsonFragment([
            'code' => 'MONTHLY_MESSAGES_LIMIT_REACHED',
            'limit' => 2,
            'current' => 2,
        ]);

        $this->assertDatabaseMissing('messages', [
            'body' => 'Third message should fail',
        ]);
    }

    public function test_internal_notes_are_excluded_from_message_limit_and_not_blocked(): void
    {
        // Pre-fill 2 outbound messages to reach the cap
        Message::create([
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Existing msg 1',
        ]);
        Message::create([
            'conversation_id' => $this->conversation->id,
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Existing msg 2',
        ]);

        // Verify cap is reached for outbound customer messages
        $check = $this->limitService->canSendOutboundMessage($this->tenant->fresh());
        $this->assertFalse($check['allowed']);

        // Adding an internal note should still succeed
        $response = $this->actingAs($this->user)->postJson("/api/conversations/{$this->conversation->id}/notes", [
            'body' => 'Internal agent note regarding customer request.',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $this->conversation->id,
            'message_type' => 'note',
            'body' => 'Internal agent note regarding customer request.',
        ]);

        // And note does NOT count toward outbound messages
        $this->assertEquals(2, $this->tenant->fresh()->getMonthlyOutboundMessagesCount());
    }

    public function test_inbound_messages_are_never_blocked_by_message_cap(): void
    {
        // Pre-fill messages to exceed cap
        for ($i = 0; $i < 3; $i++) {
            Message::create([
                'conversation_id' => $this->conversation->id,
                'direction' => 'outbound',
                'message_type' => 'text',
                'body' => "Outbound {$i}",
            ]);
        }

        // Receiving an inbound message from contact
        $inbound = Message::create([
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Customer reply should always arrive safely!',
            'sender_identifier' => '+15551234567',
            'delivery_status' => 'delivered',
        ]);

        $this->assertNotNull($inbound->id);
        $this->assertDatabaseHas('messages', [
            'id' => $inbound->id,
            'direction' => 'inbound',
        ]);
    }

    public function test_superadmin_can_set_and_update_monthly_messages_limit(): void
    {
        $role = AdminRole::firstOrCreate(
            ['name' => 'Super Admin'],
            ['permissions' => ['*']]
        );

        $admin = Admin::firstOrCreate(
            ['email' => 'admin@whatsomni.test'],
            [
                'role_id' => $role->id,
                'first_name' => 'Super',
                'last_name' => 'Admin',
                'password' => bcrypt('password123'),
                'status' => 'active',
            ]
        );

        Currency::where('code', '!=', 'USD')->update(['is_active' => false]);
        $currency = Currency::where('code', 'USD')->first();
        if (!$currency) {
            $currency = Currency::create([
                'code' => 'USD',
                'symbol' => '$',
                'name' => 'US Dollar',
                'exchange_rate' => 1.0,
                'is_active' => true,
                'is_default' => true,
            ]);
        } else {
            $currency->update(['is_active' => true, 'is_default' => true]);
        }

        // Create new plan with monthly_messages_limit = 5000
        $response = $this->actingAs($admin, 'admin')->postJson('/api/admin/plans', [
            'name' => 'Enterprise 5k Messages',
            'trial_days' => 14,
            'max_team_members' => 10,
            'max_campaigns' => 20,
            'max_integrations' => 10,
            'own_crm_access' => true,
            'max_channels' => 10,
            'max_automations' => 15,
            'monthly_messages_limit' => 5000,
            'sort_order' => 5,
            'is_active' => true,
            'prices' => [
                ['currency_id' => $currency->id, 'amount' => 9900, 'billing_interval' => 'month'],
                ['currency_id' => $currency->id, 'amount' => 99000, 'billing_interval' => 'year'],
            ],
        ]);

        $response->assertStatus(201);
        $planId = $response->json('plan.id');
        $this->assertDatabaseHas('plans', [
            'id' => $planId,
            'monthly_messages_limit' => 5000,
        ]);

        // Update to unlimited (-1)
        $updateResponse = $this->actingAs($admin, 'admin')->putJson("/api/admin/plans/{$planId}", [
            'name' => 'Enterprise Unlimited Messages',
            'trial_days' => 14,
            'max_team_members' => 10,
            'max_campaigns' => 20,
            'max_integrations' => 10,
            'own_crm_access' => true,
            'max_channels' => 10,
            'max_automations' => 15,
            'monthly_messages_limit' => -1,
            'sort_order' => 5,
            'is_active' => true,
            'prices' => [
                ['currency_id' => $currency->id, 'amount' => 9900, 'billing_interval' => 'month'],
                ['currency_id' => $currency->id, 'amount' => 99000, 'billing_interval' => 'year'],
            ],
        ]);

        $updateResponse->assertStatus(200);
        $this->assertDatabaseHas('plans', [
            'id' => $planId,
            'monthly_messages_limit' => -1,
        ]);
    }
}
