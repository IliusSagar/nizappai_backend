<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamChannelAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $owner;
    protected User $agent;
    protected Role $ownerRole;
    protected Role $agentRole;
    protected ChannelConnection $whatsappChannel;
    protected ChannelConnection $instagramChannel;
    protected Contact $contact;
    protected Conversation $whatsappConversation;
    protected Conversation $instagramConversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['company_name' => 'OmniCorp Workspace']);

        $this->ownerRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'owner',
            'display_name' => 'Owner',
            'permissions' => ['inbox' => ['read', 'write'], 'settings' => ['read', 'write']],
        ]);

        $this->agentRole = Role::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'agent',
            'display_name' => 'Support Agent',
            'permissions' => ['inbox' => ['read', 'write']],
        ]);

        $this->owner = User::create([
            'first_name' => 'Workspace',
            'last_name' => 'Owner',
            'email' => 'owner@omnicorp.io',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
            'role_id' => $this->ownerRole->id,
            'channel_access_type' => 'all',
            'status' => 'active',
        ]);

        $this->agent = User::create([
            'first_name' => 'Sarah',
            'last_name' => 'Agent',
            'email' => 'sarah@omnicorp.io',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
            'role_id' => $this->agentRole->id,
            'channel_access_type' => 'all',
            'status' => 'active',
        ]);

        $this->whatsappChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsApp Support Line',
            'status' => 'connected',
            'credentials' => ['phone_number_id' => '12345'],
        ]);

        $this->instagramChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'instagram',
            'name' => 'Instagram Direct',
            'status' => 'connected',
            'credentials' => ['page_id' => '67890'],
        ]);

        $this->contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alex',
            'last_name' => 'Customer',
            'phone' => '+15551234567',
            'email' => 'alex@example.com',
        ]);

        $this->whatsappConversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->whatsappChannel->id,
            'contact_id' => $this->contact->id,
            'external_chat_id' => '+15551234567',
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        $this->instagramConversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_connection_id' => $this->instagramChannel->id,
            'contact_id' => $this->contact->id,
            'external_chat_id' => 'ig_user_12345',
            'status' => 'open',
            'last_message_at' => now(),
        ]);
    }

    /**
     * Test assigning specific channels to a team member.
     */
    public function test_can_assign_channels_to_member(): void
    {
        $response = $this->actingAs($this->owner)->postJson("/api/members/{$this->agent->id}/channels", [
            'channel_access_type' => 'custom',
            'channel_ids' => [$this->whatsappChannel->id],
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('member.channel_access_type', 'custom');
        $this->assertCount(1, $response->json('member.channel_connections'));
        $this->assertEquals($this->whatsappChannel->id, $response->json('member.channel_connections.0.id'));

        $this->agent->refresh();
        $this->assertEquals('custom', $this->agent->channel_access_type);
        $this->assertEquals([$this->whatsappChannel->id], $this->agent->getAccessibleChannelIds());
    }

    /**
     * Test that restricted team member only sees assigned channel conversations in inbox.
     */
    public function test_restricted_member_only_sees_assigned_channel_conversations(): void
    {
        // 1. When agent has 'all' access, receives both conversations
        $responseAll = $this->actingAs($this->agent)->getJson('/api/conversations');
        $responseAll->assertStatus(200);
        $this->assertCount(2, $responseAll->json());

        // 2. Restrict agent to WhatsApp only
        $this->agent->update(['channel_access_type' => 'custom']);
        $this->agent->channelConnections()->sync([$this->whatsappChannel->id]);

        $responseCustom = $this->actingAs($this->agent)->getJson('/api/conversations');
        $responseCustom->assertStatus(200);
        $this->assertCount(1, $responseCustom->json());
        $this->assertEquals($this->whatsappConversation->id, $responseCustom->json('0.id'));
    }

    /**
     * Test that restricted team member cannot access unassigned channel conversation.
     */
    public function test_restricted_member_forbidden_from_unassigned_channel_conversation(): void
    {
        // Restrict agent to WhatsApp only
        $this->agent->update(['channel_access_type' => 'custom']);
        $this->agent->channelConnections()->sync([$this->whatsappChannel->id]);

        // Allowed to view WhatsApp conversation
        $this->actingAs($this->agent)
            ->getJson("/api/conversations/{$this->whatsappConversation->id}")
            ->assertStatus(200);

        // Forbidden from viewing Instagram conversation
        $this->actingAs($this->agent)
            ->getJson("/api/conversations/{$this->instagramConversation->id}")
            ->assertStatus(403);

        // Forbidden from sending message to Instagram conversation
        $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$this->instagramConversation->id}/send", [
                'body' => 'Unauthorized attempt',
            ])
            ->assertStatus(403);

        // Forbidden from adding internal note to Instagram conversation
        $this->actingAs($this->agent)
            ->postJson("/api/conversations/{$this->instagramConversation->id}/notes", [
                'body' => 'Unauthorized note attempt',
            ])
            ->assertStatus(403);
    }

    /**
     * Test that restricted team member cannot start a conversation on unassigned channel.
     */
    public function test_restricted_member_forbidden_from_starting_conversation_on_unassigned_channel(): void
    {
        $this->agent->update(['channel_access_type' => 'custom']);
        $this->agent->channelConnections()->sync([$this->whatsappChannel->id]);

        // Allowed on WhatsApp
        $this->actingAs($this->agent)
            ->postJson('/api/conversations/start', [
                'contact_id' => $this->contact->id,
                'channel_connection_id' => $this->whatsappChannel->id,
            ])
            ->assertStatus(200);

        // Forbidden on Instagram
        $this->actingAs($this->agent)
            ->postJson('/api/conversations/start', [
                'contact_id' => $this->contact->id,
                'channel_connection_id' => $this->instagramChannel->id,
            ])
            ->assertStatus(403);
    }

    /**
     * Test that GET /api/channels filters out unassigned channels for restricted member.
     */
    public function test_channels_list_filtered_for_restricted_member(): void
    {
        $this->agent->update(['channel_access_type' => 'custom']);
        $this->agent->channelConnections()->sync([$this->whatsappChannel->id]);

        $response = $this->actingAs($this->agent)->getJson('/api/channels');
        $response->assertStatus(200);
        $this->assertCount(1, $response->json());
        $this->assertEquals($this->whatsappChannel->id, $response->json('0.id'));

        // Owner receives all channels
        $responseOwner = $this->actingAs($this->owner)->getJson('/api/channels');
        $responseOwner->assertStatus(200);
        $this->assertCount(2, $responseOwner->json());
    }

    /**
     * Test updating teammates assigned to a specific channel.
     */
    public function test_can_update_channel_members(): void
    {
        $response = $this->actingAs($this->owner)->postJson("/api/channels/{$this->whatsappChannel->id}/members", [
            'user_ids' => [$this->agent->id],
        ]);

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('channel.assigned_users'));
        $this->assertEquals($this->agent->id, $response->json('channel.assigned_users.0.id'));
    }

    /**
     * Test that accepting an invitation with assigned channels syncs them to the created user.
     */
    public function test_invitation_with_assigned_channels_syncs_on_acceptance(): void
    {
        $token = 'test_token_abc_123';
        TeamInvitation::create([
            'tenant_id' => $this->tenant->id,
            'email' => 'newhire@omnicorp.io',
            'role_id' => $this->agentRole->id,
            'channel_access_type' => 'custom',
            'assigned_channel_ids' => [$this->instagramChannel->id],
            'token' => $token,
            'status' => 'pending',
            'expires_at' => now()->addDays(3),
        ]);

        $response = $this->postJson('/api/invitations/accept', [
            'token' => $token,
            'first_name' => 'David',
            'last_name' => 'Newhire',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertStatus(200);

        $createdUser = User::where('email', 'newhire@omnicorp.io')->first();
        $this->assertNotNull($createdUser);
        $this->assertEquals('custom', $createdUser->channel_access_type);
        $this->assertCount(1, $createdUser->channelConnections);
        $this->assertEquals($this->instagramChannel->id, $createdUser->channelConnections->first()->id);
    }
}
