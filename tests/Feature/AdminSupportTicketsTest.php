<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Tenant;
use App\Models\User;
use App\Models\SupportTicket;

class AdminSupportTicketsTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $role;
    protected Tenant $tenant;
    protected User $user;
    protected SupportTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->role = AdminRole::create([
            'name' => 'Super Admin',
            'permissions' => ['*'],
        ]);

        $this->admin = Admin::create([
            'role_id' => $this->role->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'admin_tickets_test@whatsomni.com',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Tenant Dev Workspace',
            'domain' => 'tenant-dev',
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@whatsomni.com',
            'password' => bcrypt('password123'),
            'role' => 'owner',
        ]);

        $this->ticket = SupportTicket::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'subject' => 'Database Sync Issue',
            'description' => 'Unable to sync records to HubSpot CRM.',
            'type' => 'technical',
            'priority' => 'high',
            'status' => 'open',
        ]);
    }

    /**
     * Test admin can fetch tickets index.
     */
    public function test_admin_can_fetch_tickets_index(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'tickets' => [
                    'data' => [
                        '*' => [
                            'id',
                            'subject',
                            'type',
                            'priority',
                            'status',
                            'user',
                            'tenant'
                        ]
                    ]
                ]
            ]);
    }

    /**
     * Test admin can search tickets by query parameter.
     */
    public function test_admin_can_search_tickets(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?search=Database');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data')
            ->assertJsonPath('tickets.data.0.subject', 'Database Sync Issue');

        $responseEmpty = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?search=NonExistingTerm');

        $responseEmpty->assertStatus(200)
            ->assertJsonCount(0, 'tickets.data');
    }

    /**
     * Test admin can view specific ticket thread.
     */
    public function test_admin_can_view_support_ticket(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->getJson("/api/admin/tickets/{$this->ticket->id}");

        $response->assertStatus(200)
            ->assertJsonPath('ticket.id', $this->ticket->id)
            ->assertJsonStructure([
                'ticket' => [
                    'id',
                    'messages'
                ]
            ]);
    }

    /**
     * Test admin can reply to support ticket.
     */
    public function test_admin_can_reply_to_ticket(): void
    {
        $payload = [
            'message' => 'We are working on this sync issue. It will be resolved shortly.',
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->postJson("/api/admin/tickets/{$this->ticket->id}/reply", $payload);

        $response->assertStatus(201)
            ->assertJsonPath('reply.is_admin_reply', true);

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $this->ticket->id,
            'is_admin_reply' => true,
            'message' => $payload['message'],
        ]);
    }

    /**
     * Test admin can update ticket status and tenant receives notification.
     */
    public function test_admin_can_update_ticket_status(): void
    {
        $payload = [
            'status' => 'resolved',
        ];

        $response = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/tickets/{$this->ticket->id}/status", $payload);

        $response->assertStatus(200)
            ->assertJsonPath('ticket.status', 'resolved');

        $this->ticket->refresh();
        $this->assertEquals('resolved', $this->ticket->status);

        $this->assertDatabaseHas('notifications', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'type' => 'support_ticket_status',
        ]);
    }

    /**
     * Test admin filtering tickets by status, priority, type, and tenant_id.
     */
    public function test_admin_can_filter_tickets(): void
    {
        // Create another ticket with different priority and type
        $ticket2 = SupportTicket::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'subject' => 'Billing Question',
            'description' => 'Invoice clarification needed.',
            'type' => 'billing',
            'priority' => 'low',
            'status' => 'in_progress',
        ]);

        // Filter by status
        $resStatus = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?status=in_progress');
        $resStatus->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data')
            ->assertJsonPath('tickets.data.0.id', $ticket2->id);

        // Filter by priority
        $resPriority = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?priority=high');
        $resPriority->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data')
            ->assertJsonPath('tickets.data.0.id', $this->ticket->id);

        // Filter by type
        $resType = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?type=billing');
        $resType->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data')
            ->assertJsonPath('tickets.data.0.id', $ticket2->id);

        // Filter by tenant_id
        $resTenant = $this->actingAs($this->admin, 'admin')
            ->getJson("/api/admin/tickets?tenant_id={$this->tenant->id}");
        $resTenant->assertStatus(200)
            ->assertJsonCount(2, 'tickets.data');
    }

    /**
     * Test searching tickets by company name, user name, and user email.
     */
    public function test_admin_can_search_by_tenant_and_user(): void
    {
        // Search by company name
        $resCompany = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?search=Tenant+Dev');
        $resCompany->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data');

        // Search by user email
        $resEmail = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?search=john.doe@whatsomni.com');
        $resEmail->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data');

        // Search by user name
        $resName = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?search=John');
        $resName->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data');
    }

    /**
     * Test replying to a resolved or closed ticket automatically re-opens it.
     */
    public function test_reply_to_resolved_ticket_reopens_it(): void
    {
        $this->ticket->update(['status' => 'resolved']);

        $response = $this->actingAs($this->admin, 'admin')
            ->postJson("/api/admin/tickets/{$this->ticket->id}/reply", [
                'message' => 'Follow up on the resolved ticket.',
            ]);

        $response->assertStatus(201);
        $this->ticket->refresh();
        $this->assertEquals('open', $this->ticket->status);
    }

    /**
     * Test validation errors when updating ticket status or replying with empty message.
     */
    public function test_ticket_validation_failures(): void
    {
        // Empty reply message
        $resReply = $this->actingAs($this->admin, 'admin')
            ->postJson("/api/admin/tickets/{$this->ticket->id}/reply", [
                'message' => '',
            ]);
        $resReply->assertStatus(422)
            ->assertJsonValidationErrors(['message']);

        // Invalid status
        $resStatus = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/tickets/{$this->ticket->id}/status", [
                'status' => 'invalid_status',
            ]);
        $resStatus->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // Non-existent ticket 404
        $resNotFound = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets/99999');
        $resNotFound->assertStatus(404);
    }

    /**
     * Test admin can reply with attachment and admin_id is attributed.
     */
    public function test_admin_reply_with_attachment_and_attribution(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $fakeFile = \Illuminate\Http\UploadedFile::fake()->image('admin_patch.png');

        $response = $this->actingAs($this->admin, 'admin')
            ->postJson("/api/admin/tickets/{$this->ticket->id}/reply", [
                'message' => 'Please review this configuration screenshot.',
                'attachment' => $fakeFile,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('reply.is_admin_reply', true);

        $reply = \App\Models\SupportTicketMessage::where('support_ticket_id', $this->ticket->id)
            ->where('is_admin_reply', true)
            ->where('message', 'Please review this configuration screenshot.')
            ->first();

        $this->assertNotNull($reply);
        $this->assertEquals($this->admin->id, $reply->admin_id);
        $this->assertNotNull($reply->attachment_url);
        $this->assertStringContainsString('admin_patch.png', $reply->attachment_url);
    }

    /**
     * Test admin filtering with all keyword does not filter out tickets.
     */
    public function test_admin_filtering_with_all_keyword(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/tickets?status=all&priority=all&type=all&tenant_id=all');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'tickets.data');
    }
}
