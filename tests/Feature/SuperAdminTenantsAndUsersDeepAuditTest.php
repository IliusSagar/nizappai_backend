<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUserMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SuperAdminTenantsAndUsersDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $adminRole;
    protected Currency $currency;
    protected Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = AdminRole::create([
            'name' => 'Super Administrator',
            'permissions' => ['*'],
        ]);

        $this->admin = Admin::create([
            'role_id' => $this->adminRole->id,
            'first_name' => 'Root',
            'last_name' => 'Superadmin',
            'email' => 'root.admin@whatsomni.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $this->currency = Currency::firstOrCreate(
            ['code' => 'USD'],
            [
                'name' => 'US Dollar',
                'symbol' => '$',
                'is_default' => true,
                'exchange_rate' => 1.0,
                'status' => 'active',
            ]
        );

        $this->plan = Plan::firstOrCreate(
            ['name' => 'Enterprise Growth'],
            [
                'description' => 'Unlimited workspace scale',
                'trial_days' => 14,
                'max_team_members' => 50,
                'max_campaigns' => 100,
                'max_integrations' => 10,
                'own_crm_access' => true,
                'max_channels' => 10,
                'max_automations' => 20,
                'sort_order' => 1,
                'is_active' => true,
            ]
        );
    }

    /**
     * 1. Test tenant CRUD lifecycle with owner creation, memberships, audit logs, and cascading soft-delete.
     */
    public function test_tenant_crud_full_lifecycle(): void
    {
        $this->actingAs($this->admin, 'admin');

        // CREATE
        $createResponse = $this->postJson('/api/admin/tenants', [
            'company_name' => 'Apex Cloud Systems',
            'team_size' => '11-50',
            'industry_category' => 'Cloud Infrastructure',
            'plan_id' => $this->plan->id,
            'currency_id' => $this->currency->id,
            'status' => 'active',
            'first_name' => 'Alex',
            'last_name' => 'Vance',
            'email' => 'alex.vance@apexcloud.test',
            'password' => 'Password123#Secure',
        ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('tenant.company_name', 'Apex Cloud Systems')
            ->assertJsonPath('user.email', 'alex.vance@apexcloud.test');

        $tenantId = $createResponse->json('tenant.id');
        $userId = $createResponse->json('user.id');

        // Assert database records
        $this->assertDatabaseHas('tenants', [
            'id' => $tenantId,
            'company_name' => 'Apex Cloud Systems',
            'owner_id' => $userId,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('tenant_users', [
            'id' => $userId,
            'tenant_id' => $tenantId,
            'email' => 'alex.vance@apexcloud.test',
        ]);

        // Membership schema check (role_id must be populated and is_owner true)
        $this->assertDatabaseHas('tenant_user_memberships', [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'is_owner' => 1,
        ]);

        // Audit Log check
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->admin->id,
            'action' => 'create_tenant',
            'subject_id' => $tenantId,
        ]);

        // SHOW
        $showResponse = $this->getJson("/api/admin/tenants/{$tenantId}");
        $showResponse->assertStatus(200)
            ->assertJsonPath('tenant.id', $tenantId)
            ->assertJsonCount(1, 'users')
            ->assertJsonPath('users.0.role.name', 'owner');

        // UPDATE
        $updateResponse = $this->putJson("/api/admin/tenants/{$tenantId}", [
            'company_name' => 'Apex Cloud Systems International',
            'team_size' => '51-200',
            'industry_category' => 'Enterprise AI Infrastructure',
            'status' => 'suspended',
            'plan_id' => $this->plan->id,
            'currency_id' => $this->currency->id,
        ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('tenant.company_name', 'Apex Cloud Systems International')
            ->assertJsonPath('tenant.status', 'suspended');

        $this->assertDatabaseHas('tenants', [
            'id' => $tenantId,
            'company_name' => 'Apex Cloud Systems International',
            'status' => 'suspended',
            'team_size' => '51-200',
            'industry_category' => 'Enterprise AI Infrastructure',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->admin->id,
            'action' => 'update_tenant',
            'subject_id' => $tenantId,
        ]);

        // Attach personal access token to user to verify cascading revocation
        $user = User::find($userId);
        $user->createToken('test-mobile-token');
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_type' => User::class,
            'tokenable_id' => $userId,
        ]);

        // DELETE
        $deleteResponse = $this->deleteJson("/api/admin/tenants/{$tenantId}");
        $deleteResponse->assertStatus(200);

        // Verify soft delete of tenant and user
        $this->assertSoftDeleted('tenants', ['id' => $tenantId]);
        $this->assertSoftDeleted('tenant_users', ['id' => $userId]);

        // Verify cascading cleanup of tokens and memberships
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_type' => User::class,
            'tokenable_id' => $userId,
        ]);
        $this->assertDatabaseMissing('tenant_user_memberships', [
            'tenant_id' => $tenantId,
        ]);

        // Audit Log check
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->admin->id,
            'action' => 'delete_tenant',
            'subject_id' => $tenantId,
        ]);
    }

    /**
     * 2. Test multi-attribute tenant search and filters (including status 'all' guard and users_count).
     */
    public function test_tenant_search_and_filters(): void
    {
        $this->actingAs($this->admin, 'admin');

        $t1 = Tenant::create([
            'company_name' => 'Acme FinTech Global',
            'industry_category' => 'Financial Services',
            'status' => 'active',
            'currency_id' => $this->currency->id,
        ]);

        $u1 = User::create([
            'tenant_id' => $t1->id,
            'first_name' => 'Sarah',
            'last_name' => 'Connor',
            'email' => 'sarah.connor@acmefintech.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $t1->owner_id = $u1->id;
        $t1->save();

        $t2 = Tenant::create([
            'company_name' => 'Cyberdyne Robotics',
            'industry_category' => 'Artificial Intelligence',
            'status' => 'suspended',
            'currency_id' => $this->currency->id,
        ]);

        $u2 = User::create([
            'tenant_id' => $t2->id,
            'first_name' => 'Miles',
            'last_name' => 'Dyson',
            'email' => 'miles.dyson@cyberdyne.test',
            'password' => bcrypt('password123'),
            'status' => 'suspended',
        ]);
        $t2->owner_id = $u2->id;
        $t2->save();

        // 1. Search by company name
        $res = $this->getJson('/api/admin/tenants?search=FinTech');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('tenants'));
        $this->assertEquals('Acme FinTech Global', $res->json('tenants.0.company_name'));
        $this->assertArrayHasKey('users_count', $res->json('tenants.0'));

        // 2. Search by industry category
        $res = $this->getJson('/api/admin/tenants?search=Artificial+Intelligence');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('tenants'));
        $this->assertEquals('Cyberdyne Robotics', $res->json('tenants.0.company_name'));

        // 3. Search by owner email
        $res = $this->getJson('/api/admin/tenants?search=sarah.connor');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('tenants'));
        $this->assertEquals('Acme FinTech Global', $res->json('tenants.0.company_name'));

        // 4. Search by numeric tenant ID
        $res = $this->getJson("/api/admin/tenants?search={$t2->id}");
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('tenants'));
        $this->assertEquals('Cyberdyne Robotics', $res->json('tenants.0.company_name'));

        // 5. Filter by status 'active'
        $res = $this->getJson('/api/admin/tenants?status=active');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('tenants'));
        $this->assertEquals('Acme FinTech Global', $res->json('tenants.0.company_name'));

        // 6. Filter by status 'all' (should return all non-deleted tenants, not filter for string 'all')
        $res = $this->getJson('/api/admin/tenants?status=all');
        $res->assertStatus(200);
        $this->assertCount(2, $res->json('tenants'));
    }

    /**
     * 3. Test user CRUD lifecycle: creation, update without/with password, deletion, and audit logging.
     */
    public function test_user_crud_full_lifecycle(): void
    {
        $this->actingAs($this->admin, 'admin');

        $tenant = Tenant::create([
            'company_name' => 'Starlight Studios',
            'status' => 'active',
            'currency_id' => $this->currency->id,
        ]);

        $systemRole = Role::create([
            'name' => 'manager',
            'display_name' => 'Workspace Manager',
            'permissions' => json_encode(['campaigns.*', 'contacts.*']),
        ]);

        // CREATE
        $createResponse = $this->postJson('/api/admin/users', [
            'tenant_id' => $tenant->id,
            'first_name' => 'Clara',
            'last_name' => 'Oswald',
            'email' => 'clara.oswald@starlight.test',
            'password' => 'Password123#Secure',
            'role_id' => $systemRole->id,
            'status' => 'active',
        ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('user.email', 'clara.oswald@starlight.test')
            ->assertJsonPath('user.role.name', 'manager');

        $userId = $createResponse->json('user.id');

        $this->assertDatabaseHas('tenant_users', [
            'id' => $userId,
            'tenant_id' => $tenant->id,
            'email' => 'clara.oswald@starlight.test',
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('tenant_user_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $userId,
            'role_id' => $systemRole->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->admin->id,
            'action' => 'create_user',
            'subject_id' => $userId,
        ]);

        // SHOW
        $showResponse = $this->getJson("/api/admin/users/{$userId}");
        $showResponse->assertStatus(200)
            ->assertJsonPath('user.id', $userId)
            ->assertJsonPath('user.tenant.id', $tenant->id);

        // UPDATE (without changing password - send empty password or omit)
        $origUser = User::find($userId);
        $origPasswordHash = $origUser->password;

        $updateResponse = $this->putJson("/api/admin/users/{$userId}", [
            'tenant_id' => $tenant->id,
            'first_name' => 'Clara',
            'last_name' => 'Oswald-Updated',
            'email' => 'clara.oswald.updated@starlight.test',
            'password' => '', // blank password should be ignored
            'role_id' => $systemRole->id,
            'status' => 'suspended',
        ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('user.last_name', 'Oswald-Updated')
            ->assertJsonPath('user.status', 'suspended');

        $updatedUser = User::find($userId);
        $this->assertEquals($origPasswordHash, $updatedUser->password, 'Password must not change when submitted blank');

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->admin->id,
            'action' => 'update_user',
            'subject_id' => $userId,
        ]);

        // UPDATE (with new password)
        $newPasswordResponse = $this->putJson("/api/admin/users/{$userId}", [
            'tenant_id' => $tenant->id,
            'first_name' => 'Clara',
            'last_name' => 'Oswald-Updated',
            'email' => 'clara.oswald.updated@starlight.test',
            'password' => 'NewSecretKey987#',
            'role_id' => $systemRole->id,
            'status' => 'active',
        ]);

        $newPasswordResponse->assertStatus(200);
        $userWithNewPass = User::find($userId);
        $this->assertTrue(Hash::check('NewSecretKey987#', $userWithNewPass->password));

        // DELETE
        $deleteResponse = $this->deleteJson("/api/admin/users/{$userId}");
        $deleteResponse->assertStatus(200);

        $this->assertSoftDeleted('tenant_users', ['id' => $userId]);
        $this->assertDatabaseMissing('tenant_user_memberships', ['user_id' => $userId]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->admin->id,
            'action' => 'delete_user',
            'subject_id' => $userId,
        ]);
    }

    /**
     * 4. Test cross-tenant role security boundary: role belonging to Tenant A cannot be assigned to user in Tenant B.
     */
    public function test_user_cross_tenant_role_boundary_enforced(): void
    {
        $this->actingAs($this->admin, 'admin');

        $tenantA = Tenant::create(['company_name' => 'Tenant Alpha', 'status' => 'active']);
        $tenantB = Tenant::create(['company_name' => 'Tenant Beta', 'status' => 'active']);

        // Custom role scoped specifically to Tenant A
        $roleTenantA = Role::create([
            'tenant_id' => $tenantA->id,
            'name' => 'alpha_specialist',
            'display_name' => 'Alpha Specialist',
            'permissions' => json_encode(['read']),
        ]);

        // Attempt to create user in Tenant B with Tenant A's scoped role
        $response = $this->postJson('/api/admin/users', [
            'tenant_id' => $tenantB->id,
            'first_name' => 'Infiltrator',
            'last_name' => 'User',
            'email' => 'infiltrator@beta.test',
            'password' => 'Password123#Secure',
            'role_id' => $roleTenantA->id,
            'status' => 'active',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['role_id']);
    }

    /**
     * 5. Test user creation rejects soft-deleted tenants.
     */
    public function test_user_creation_rejects_soft_deleted_tenant(): void
    {
        $this->actingAs($this->admin, 'admin');

        $archivedTenant = Tenant::create(['company_name' => 'Archived Legacy Corp', 'status' => 'active']);
        $archivedTenant->delete(); // Soft delete

        $role = Role::create(['name' => 'guest', 'display_name' => 'Guest', 'permissions' => json_encode([])]);

        $response = $this->postJson('/api/admin/users', [
            'tenant_id' => $archivedTenant->id,
            'first_name' => 'Ghost',
            'last_name' => 'User',
            'email' => 'ghost@archived.test',
            'password' => 'Password123#Secure',
            'role_id' => $role->id,
            'status' => 'active',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['tenant_id']);
    }

    /**
     * 6. Test user list search, pagination, status and tenant_id filtering with 'all' guard.
     */
    public function test_user_search_and_filters(): void
    {
        $this->actingAs($this->admin, 'admin');

        $tenant1 = Tenant::create(['company_name' => 'Workspace One', 'status' => 'active']);
        $tenant2 = Tenant::create(['company_name' => 'Workspace Two', 'status' => 'active']);

        $role = Role::create(['name' => 'member', 'display_name' => 'Member', 'permissions' => json_encode([])]);

        User::create([
            'tenant_id' => $tenant1->id,
            'first_name' => 'Alice',
            'last_name' => 'Kingsleigh',
            'email' => 'alice@wonderland.test',
            'password' => bcrypt('password123'),
            'role_id' => $role->id,
            'status' => 'active',
        ]);

        User::create([
            'tenant_id' => $tenant2->id,
            'first_name' => 'Mad',
            'last_name' => 'Hatter',
            'email' => 'hatter@wonderland.test',
            'password' => bcrypt('password123'),
            'role_id' => $role->id,
            'status' => 'suspended',
        ]);

        // Search by name
        $res = $this->getJson('/api/admin/users?search=Alice');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('users.data'));
        $this->assertEquals('alice@wonderland.test', $res->json('users.data.0.email'));

        // Search by company workspace name
        $res = $this->getJson('/api/admin/users?search=Workspace+Two');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('users.data'));
        $this->assertEquals('hatter@wonderland.test', $res->json('users.data.0.email'));

        // Filter by status 'active'
        $res = $this->getJson('/api/admin/users?status=active');
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('users.data'));

        // Filter by status 'all'
        $res = $this->getJson('/api/admin/users?status=all');
        $res->assertStatus(200);
        $this->assertCount(2, $res->json('users.data'));

        // Filter by tenant_id
        $res = $this->getJson("/api/admin/users?tenant_id={$tenant1->id}");
        $res->assertStatus(200);
        $this->assertCount(1, $res->json('users.data'));

        // Filter by tenant_id 'all'
        $res = $this->getJson('/api/admin/users?tenant_id=all');
        $res->assertStatus(200);
        $this->assertCount(2, $res->json('users.data'));
    }

    /**
     * 7. Test deleting an owner user reassigns workspace ownership to next tenant user or clears to null.
     */
    public function test_delete_tenant_owner_reassigns_ownership_or_clears(): void
    {
        $this->actingAs($this->admin, 'admin');

        $tenant = Tenant::create(['company_name' => 'Sovereign Corp', 'status' => 'active']);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Initial',
            'last_name' => 'Owner',
            'email' => 'owner1@sovereign.test',
            'password' => bcrypt('password123'),
        ]);

        $secondUser = User::create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Second',
            'last_name' => 'InLine',
            'email' => 'second@sovereign.test',
            'password' => bcrypt('password123'),
        ]);

        $tenant->owner_id = $owner->id;
        $tenant->save();

        TenantUserMembership::create(['tenant_id' => $tenant->id, 'user_id' => $owner->id, 'is_owner' => true]);
        TenantUserMembership::create(['tenant_id' => $tenant->id, 'user_id' => $secondUser->id, 'is_owner' => false]);

        // Delete initial owner
        $res = $this->deleteJson("/api/admin/users/{$owner->id}");
        $res->assertStatus(200);

        // Verify tenant owner_id reassigned to secondUser
        $tenant->refresh();
        $this->assertEquals($secondUser->id, $tenant->owner_id);
        $this->assertDatabaseHas('tenant_user_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $secondUser->id,
            'is_owner' => 1,
        ]);

        // Delete second user (no users remaining in tenant)
        $res2 = $this->deleteJson("/api/admin/users/{$secondUser->id}");
        $res2->assertStatus(200);

        $tenant->refresh();
        $this->assertNull($tenant->owner_id);
    }

    /**
     * 8. Test soft-delete relationship resilience for $tenant->owner and $user->tenant.
     */
    public function test_soft_delete_relationship_resilience(): void
    {
        $tenant = Tenant::create(['company_name' => 'Resilient Technologies', 'status' => 'active']);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'email' => 'grace@resilient.test',
            'password' => bcrypt('password123'),
        ]);

        $tenant->owner_id = $owner->id;
        $tenant->save();

        // Soft delete the owner user
        $owner->delete();

        // $tenant->owner must resolve using withTrashed()
        $tenant->refresh();
        $this->assertNotNull($tenant->owner);
        $this->assertEquals('grace@resilient.test', $tenant->owner->email);

        // Now soft delete the tenant
        $tenant->delete();

        // $owner->tenant must resolve using withTrashed()
        $owner->refresh();
        $this->assertNotNull($owner->tenant);
        $this->assertEquals('Resilient Technologies', $owner->tenant->company_name);
    }

    /**
     * 9. Test tenant impersonation lifecycle: start impersonation and stop impersonation.
     */
    public function test_tenant_impersonation_lifecycle(): void
    {
        $this->actingAs($this->admin, 'admin');

        $tenant = Tenant::create(['company_name' => 'Orbital Systems', 'status' => 'active']);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Neil',
            'last_name' => 'Armstrong',
            'email' => 'neil@orbital.test',
            'password' => bcrypt('password123'),
        ]);

        $tenant->owner_id = $owner->id;
        $tenant->save();

        // Start impersonation
        $impersonateResponse = $this->postJson("/api/admin/tenants/{$tenant->id}/impersonate");
        $impersonateResponse->assertStatus(200)
            ->assertJsonStructure(['redirect_url', 'token', 'user'])
            ->assertJsonPath('user.email', 'neil@orbital.test');

        $this->assertEquals($this->admin->id, session('impersonator_admin_id'));

        // Stop impersonation
        $stopResponse = $this->postJson('/api/admin/impersonate/stop');
        $stopResponse->assertStatus(200)
            ->assertJsonStructure(['redirect_url']);

        $this->assertFalse(session()->has('impersonator_admin_id'));
    }
}
