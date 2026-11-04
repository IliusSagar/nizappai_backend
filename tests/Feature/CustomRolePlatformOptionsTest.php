<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomRolePlatformOptionsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $owner;
    private Role $ownerRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['company_name' => 'Platform Test Workspace']);
        $this->ownerRole = Role::firstOrCreate(
            ['name' => 'owner', 'tenant_id' => null],
            ['display_name' => 'Owner', 'permissions' => ['*']]
        );

        $this->owner = User::create([
            'first_name' => 'Workspace',
            'last_name' => 'Owner',
            'email' => 'owner@platformtest.io',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
            'role_id' => $this->ownerRole->id,
            'channel_access_type' => 'all',
            'status' => 'active',
        ]);
    }

    public function test_can_create_custom_role_with_whole_platform_options(): void
    {
        $allModules = [
            'dashboard' => ['read'],
            'inbox' => ['read', 'write'],
            'chatbot' => ['read', 'write'],
            'flows' => ['read', 'write'],
            'knowledge_base' => ['read'],
            'agents' => ['read', 'write'],
            'channels' => ['read'],
            'social_posts' => ['read', 'write'],
            'campaigns' => ['read', 'write'],
            'templates' => ['read', 'write'],
            'contacts' => ['read', 'write'],
            'staff' => ['read'],
            'deals' => ['read', 'write'],
            'calendar' => ['read', 'write'],
            'integrations' => ['read'],
            'team' => ['read'],
            'billing' => ['read'],
            'settings' => ['read'],
            'help' => ['read'],
        ];

        $response = $this->actingAs($this->owner)->postJson('/api/roles', [
            'display_name' => 'Platform Operations Specialist',
            'permissions' => $allModules,
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'message' => 'Custom role created successfully.',
                'role' => [
                    'display_name' => 'Platform Operations Specialist',
                    'tenant_id' => $this->tenant->id,
                ],
            ]);

        $roleId = $response->json('role.id');
        $role = Role::find($roleId);
        $this->assertNotNull($role);
        $this->assertEquals(19, count($role->permissions));
        $this->assertEquals(['read', 'write'], $role->permissions['inbox']);
        $this->assertEquals(['read', 'write'], $role->permissions['chatbot']);
        $this->assertEquals(['read'], $role->permissions['integrations']);

        // Verify in list roles endpoint
        $listResponse = $this->actingAs($this->owner)->getJson('/api/roles');
        $listResponse->assertStatus(200);
        $roles = collect($listResponse->json('roles'));
        $createdRole = $roles->firstWhere('id', $roleId);
        $this->assertNotNull($createdRole);
        $this->assertEquals(19, count($createdRole['permissions']));

        // Verify member assignment
        $member = User::create([
            'first_name' => 'Alex',
            'last_name' => 'Operator',
            'email' => 'alex@platformtest.io',
            'password' => bcrypt('password123'),
            'tenant_id' => $this->tenant->id,
            'status' => 'active',
        ]);

        $updateRoleRes = $this->actingAs($this->owner)->postJson("/api/members/{$member->id}/role", [
            'role_id' => $roleId,
        ]);
        $updateRoleRes->assertStatus(200);

        $member->refresh();
        $this->assertEquals($roleId, $member->role_id);

        // Verify delete role reassigns members safely
        Role::firstOrCreate(['name' => 'agent', 'tenant_id' => null], ['display_name' => 'Agent', 'permissions' => []]);
        $deleteRes = $this->actingAs($this->owner)->deleteJson("/api/roles/{$roleId}");
        $deleteRes->assertStatus(200);

        $this->assertNull(Role::find($roleId));
    }
}
