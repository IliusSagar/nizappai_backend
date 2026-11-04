<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupportTicketTest extends TestCase
{
    use RefreshDatabase;

    public function test_support_tickets_lifecycle_flow(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Help Desk Tenant',
            'status' => 'active',
        ]);

        $role = Role::create([
            'tenant_id' => $tenant->id,
            'name' => 'agent',
            'display_name' => 'Agent',
            'permissions' => [],
        ]);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Support',
            'last_name' => 'User',
            'email' => 'support.user@example.com',
            'password' => 'password123',
            'role_id' => $role->id,
            'status' => 'active',
        ]);

        $this->actingAs($user, 'web');

        // 1. Create a support ticket
        $responseCreate = $this->postJson('/api/help/tickets', [
            'subject' => 'Cannot connect HubSpot CRM Integration',
            'description' => 'I get a 401 error code during HubSpot sync.',
            'priority' => 'high',
            'type' => 'technical',
        ]);

        $responseCreate->assertStatus(201);
        $this->assertDatabaseHas('support_tickets', [
            'tenant_id' => $tenant->id,
            'subject' => 'Cannot connect HubSpot CRM Integration',
            'type' => 'technical',
            'priority' => 'high',
            'status' => 'open',
        ]);

        $ticketId = $responseCreate->json('ticket.id');

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticketId,
            'message' => 'I get a 401 error code during HubSpot sync.',
            'is_admin_reply' => false,
        ]);

        // 2. View tickets listing
        $responseList = $this->getJson('/api/help/tickets');
        $responseList->assertStatus(200);
        $responseList->assertJsonFragment(['subject' => 'Cannot connect HubSpot CRM Integration']);

        // 3. View ticket details thread
        $responseDetail = $this->getJson("/api/help/tickets/{$ticketId}");
        $responseDetail->assertStatus(200);
        $responseDetail->assertJsonFragment(['message' => 'I get a 401 error code during HubSpot sync.']);

        // 4. Send a reply message to the ticket
        // 5. Tenant close ticket
        $responseClose = $this->postJson("/api/help/tickets/{$ticketId}/close");
        $responseClose->assertStatus(200)
            ->assertJsonPath('ticket.status', 'closed');
        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticketId,
            'status' => 'closed',
        ]);

        // 6. Tenant reply to closed ticket re-opens it
        $responseReopen = $this->postJson("/api/help/tickets/{$ticketId}/reply", [
            'message' => 'Actually the problem returned.',
        ]);
        $responseReopen->assertStatus(200);
        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticketId,
            'status' => 'open',
        ]);
    }

    public function test_tenant_can_filter_and_search_tickets(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Search Tenant Workspace',
            'status' => 'active',
        ]);

        $role = Role::create([
            'tenant_id' => $tenant->id,
            'name' => 'admin',
            'display_name' => 'Admin',
            'permissions' => [],
        ]);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'email' => 'jane.smith@example.com',
            'password' => 'password123',
            'role_id' => $role->id,
            'status' => 'active',
        ]);

        $this->actingAs($user, 'web');

        $t1 = SupportTicket::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'subject' => 'Stripe Webhook Failed',
            'description' => 'Payment webhook 500 error',
            'type' => 'billing',
            'priority' => 'high',
            'status' => 'open',
        ]);

        $t2 = SupportTicket::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'subject' => 'Feature Request: Dark Theme',
            'description' => 'Would love dark theme in dashboard',
            'type' => 'feedback',
            'priority' => 'low',
            'status' => 'resolved',
        ]);

        // Filter by status
        $resStatus = $this->getJson('/api/help/tickets?status=resolved');
        $resStatus->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data')
            ->assertJsonPath('tickets.data.0.id', $t2->id);

        // Filter by priority
        $resPriority = $this->getJson('/api/help/tickets?priority=high');
        $resPriority->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data')
            ->assertJsonPath('tickets.data.0.id', $t1->id);

        // Filter by type
        $resType = $this->getJson('/api/help/tickets?type=billing');
        $resType->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data')
            ->assertJsonPath('tickets.data.0.id', $t1->id);

        // Search by subject
        $resSearch = $this->getJson('/api/help/tickets?search=Stripe');
        $resSearch->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data')
            ->assertJsonPath('tickets.data.0.id', $t1->id);
    }

    public function test_tenant_isolation_for_tickets(): void
    {
        $tenantA = Tenant::create(['company_name' => 'Tenant A', 'status' => 'active']);
        $tenantB = Tenant::create(['company_name' => 'Tenant B', 'status' => 'active']);

        $roleA = Role::create(['tenant_id' => $tenantA->id, 'name' => 'owner', 'display_name' => 'Owner', 'permissions' => []]);
        $roleB = Role::create(['tenant_id' => $tenantB->id, 'name' => 'owner', 'display_name' => 'Owner', 'permissions' => []]);

        $userA = User::create(['tenant_id' => $tenantA->id, 'first_name' => 'User', 'last_name' => 'A', 'email' => 'a@a.com', 'password' => 'secret', 'role_id' => $roleA->id, 'status' => 'active']);
        $userB = User::create(['tenant_id' => $tenantB->id, 'first_name' => 'User', 'last_name' => 'B', 'email' => 'b@b.com', 'password' => 'secret', 'role_id' => $roleB->id, 'status' => 'active']);

        $ticketA = SupportTicket::create([
            'tenant_id' => $tenantA->id,
            'user_id' => $userA->id,
            'subject' => 'Secret Ticket A',
            'description' => 'A private bug',
            'type' => 'technical',
            'priority' => 'high',
            'status' => 'open',
        ]);

        // User B cannot view Tenant A ticket
        $this->actingAs($userB, 'web');
        $responseShow = $this->getJson("/api/help/tickets/{$ticketA->id}");
        $responseShow->assertStatus(404);

        // User B cannot reply to Tenant A ticket
        $responseReply = $this->postJson("/api/help/tickets/{$ticketA->id}/reply", [
            'message' => 'Hacking attempt',
        ]);
        $responseReply->assertStatus(404);
    }

    public function test_ticket_creation_validation_rules(): void
    {
        $tenant = Tenant::create(['company_name' => 'Validation Tenant', 'status' => 'active']);
        $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'owner', 'display_name' => 'Owner', 'permissions' => []]);
        $user = User::create(['tenant_id' => $tenant->id, 'first_name' => 'Val', 'last_name' => 'User', 'email' => 'val@test.com', 'password' => 'secret', 'role_id' => $role->id, 'status' => 'active']);

        $this->actingAs($user, 'web');

        $response = $this->postJson('/api/help/tickets', [
            'subject' => '',
            'description' => '',
            'priority' => 'invalid_priority',
            'type' => 'invalid_type',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['subject', 'description', 'priority', 'type']);
    }

    public function test_ticket_creation_with_attachment(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $tenant = Tenant::create(['company_name' => 'Attachment Tenant', 'status' => 'active']);
        $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'owner', 'display_name' => 'Owner', 'permissions' => []]);
        $user = User::create(['tenant_id' => $tenant->id, 'first_name' => 'Att', 'last_name' => 'User', 'email' => 'att@test.com', 'password' => 'secret', 'role_id' => $role->id, 'status' => 'active']);

        $this->actingAs($user, 'web');

        $fakeFile = \Illuminate\Http\UploadedFile::fake()->image('screenshot.png');

        $response = $this->postJson('/api/help/tickets', [
            'subject' => 'UI Bug on Checkout Page',
            'description' => 'See attached screenshot of button overflow.',
            'priority' => 'high',
            'type' => 'technical_issue',
            'attachment' => $fakeFile,
        ]);

        $response->assertStatus(201);
        $ticketId = $response->json('ticket.id');

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticketId,
            'type' => 'technical',
            'priority' => 'high',
        ]);

        $firstMessage = SupportTicketMessage::where('support_ticket_id', $ticketId)->first();
        $this->assertNotNull($firstMessage->attachment_url);
        $this->assertStringContainsString('support-tickets', $firstMessage->attachment_url);
    }

    public function test_ticket_reply_with_attachment(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $tenant = Tenant::create(['company_name' => 'Reply Attachment Tenant', 'status' => 'active']);
        $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'owner', 'display_name' => 'Owner', 'permissions' => []]);
        $user = User::create(['tenant_id' => $tenant->id, 'first_name' => 'Reply', 'last_name' => 'User', 'email' => 'reply@test.com', 'password' => 'secret', 'role_id' => $role->id, 'status' => 'active']);

        $ticket = SupportTicket::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'subject' => 'Issue Discussion',
            'description' => 'Original description',
            'type' => 'general',
            'priority' => 'medium',
            'status' => 'open',
        ]);

        $this->actingAs($user, 'web');

        $fakeFile = \Illuminate\Http\UploadedFile::fake()->create('document.pdf', 150, 'application/pdf');

        $response = $this->postJson("/api/help/tickets/{$ticket->id}/reply", [
            'message' => 'Here is the invoice PDF.',
            'attachment' => $fakeFile,
        ]);

        $response->assertStatus(200);
        $reply = SupportTicketMessage::where('support_ticket_id', $ticket->id)
            ->where('message', 'Here is the invoice PDF.')
            ->first();

        $this->assertNotNull($reply);
        $this->assertNotNull($reply->attachment_url);
        $this->assertStringContainsString('document.pdf', $reply->attachment_url);
    }

    public function test_filter_with_all_keyword_does_not_filter_out_records(): void
    {
        $tenant = Tenant::create(['company_name' => 'Filter Tenant', 'status' => 'active']);
        $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'owner', 'display_name' => 'Owner', 'permissions' => []]);
        $user = User::create(['tenant_id' => $tenant->id, 'first_name' => 'Filter', 'last_name' => 'User', 'email' => 'fil@test.com', 'password' => 'secret', 'role_id' => $role->id, 'status' => 'active']);

        SupportTicket::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'subject' => 'Open Ticket',
            'description' => 'Desc 1',
            'type' => 'general',
            'priority' => 'medium',
            'status' => 'open',
        ]);

        SupportTicket::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'subject' => 'Closed Ticket',
            'description' => 'Desc 2',
            'type' => 'billing',
            'priority' => 'high',
            'status' => 'closed',
        ]);

        $this->actingAs($user, 'web');

        // Request with status=all & priority=all & type=all should return BOTH tickets
        $response = $this->getJson('/api/help/tickets?status=all&priority=all&type=all');
        $response->assertStatus(200);
        $this->assertCount(2, $response->json('tickets.data'));
    }
}
