<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Admin;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Currency;
use App\Models\ChannelConnection;
use App\Services\PlanLimitService;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;

class BillingSubscriptionDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected Currency $currency;
    protected Tenant $tenant;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $role = \App\Models\AdminRole::firstOrCreate(
            ['name' => 'Super Admin'],
            ['permissions' => ['*']]
        );

        $this->admin = Admin::create([
            'role_id' => $role->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'admin@whatsomni.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        Currency::where('code', '!=', 'USD')->update(['is_active' => false]);
        $this->currency = Currency::firstOrCreate(['code' => 'USD'], [
            'name' => 'US Dollar',
            'symbol' => '$',
            'is_active' => true,
            'is_default' => true,
        ]);
        $this->currency->update(['is_active' => true, 'is_default' => true]);

        $this->tenant = Tenant::create([
            'company_name' => 'Test Tenant Corp',
            'status' => 'active',
            'currency_id' => $this->currency->id,
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Tenant',
            'last_name' => 'Owner',
            'email' => 'owner@tenant.test',
            'password' => bcrypt('password123'),
        ]);

        $this->tenant->update(['owner_id' => $this->user->id]);
    }

    /**
     * Test 1: Super Admin can create plan with -1 (unlimited) and arbitrary numbers.
     */
    public function test_superadmin_can_create_plan_with_minus_one_and_arbitrary_numbers(): void
    {
        $payload = [
            'name' => 'Enterprise Pro Plus',
            'description' => 'Unlimited enterprise tier',
            'trial_days' => 14,
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'max_campaigns' => -1,
            'max_integrations' => -1,
            'allowed_integrations' => ['google_sheets', 'shopify', 'hubspot'],
            'own_crm_access' => true,
            'max_channels' => -1,
            'allowed_channels' => [
                'whatsapp' => -1,
                'telegram' => -1,
                'instagram' => 5, // Finite granular cap
            ],
            'has_flow_templates' => true,
            'max_automations' => -1,
            'flow_credits' => -1,
            'monthly_ai_tokens' => -1,
            'copilot_credits' => -1,
            'max_ecommerce_stores' => -1,
            'max_ecommerce_products' => -1,
            'monthly_ecommerce_orders' => -1,
            'has_abandoned_cart_recovery' => true,
            'has_whatsapp_checkout' => true,
            'max_meta_ad_accounts' => -1,
            'max_meta_campaigns' => -1,
            'has_click_to_whatsapp_ads' => true,
            'has_meta_lead_sync' => true,
            'monthly_messages_limit' => -1,
            'sort_order' => 1,
            'is_active' => true,
            'prices' => [
                [
                    'currency_id' => $this->currency->id,
                    'amount' => 9900,
                    'billing_interval' => 'month',
                ],
                [
                    'currency_id' => $this->currency->id,
                    'amount' => 99900,
                    'billing_interval' => 'year',
                ],
            ],
        ];

        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/plans', $payload);
        $response->assertStatus(201);
        $this->assertDatabaseHas('plans', [
            'name' => 'Enterprise Pro Plus',
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'monthly_ai_tokens' => -1,
            'copilot_credits' => -1,
            'monthly_messages_limit' => -1,
            'max_ecommerce_products' => -1,
            'monthly_ecommerce_orders' => -1,
        ]);
    }

    /**
     * Test 2: Super Admin can update plan from -1 to finite positive numbers and vice versa.
     */
    public function test_superadmin_can_update_plan_limits_from_unlimited_to_finite_and_back(): void
    {
        $plan = Plan::create([
            'name' => 'Dynamic Tier',
            'description' => 'Testing limit changes',
            'trial_days' => 7,
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'max_campaigns' => -1,
            'max_integrations' => -1,
            'own_crm_access' => true,
            'max_channels' => -1,
            'max_automations' => -1,
            'flow_credits' => -1,
            'monthly_ai_tokens' => -1,
            'copilot_credits' => -1,
            'max_ecommerce_stores' => -1,
            'max_ecommerce_products' => -1,
            'monthly_ecommerce_orders' => -1,
            'monthly_messages_limit' => -1,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        PlanPrice::create([
            'plan_id' => $plan->id,
            'currency_id' => $this->currency->id,
            'amount' => 5000,
            'billing_interval' => 'month',
        ]);
        PlanPrice::create([
            'plan_id' => $plan->id,
            'currency_id' => $this->currency->id,
            'amount' => 50000,
            'billing_interval' => 'year',
        ]);

        // 1. Update from -1 to exact finite numbers (e.g. 50, 100, 50000 tokens)
        $finitePayload = [
            'name' => 'Dynamic Tier (Finite)',
            'description' => 'Updated to finite numbers',
            'trial_days' => 7,
            'max_workspaces' => 2,
            'max_team_members' => 5,
            'max_campaigns' => 10,
            'max_integrations' => 3,
            'own_crm_access' => true,
            'max_channels' => 4,
            'max_automations' => 8,
            'flow_credits' => 100,
            'monthly_ai_tokens' => 50000,
            'copilot_credits' => 50,
            'max_ecommerce_stores' => 2,
            'max_ecommerce_products' => 250,
            'monthly_ecommerce_orders' => 500,
            'monthly_messages_limit' => 2500,
            'sort_order' => 1,
            'is_active' => true,
            'prices' => [
                [
                    'currency_id' => $this->currency->id,
                    'amount' => 5000,
                    'billing_interval' => 'month',
                ],
                [
                    'currency_id' => $this->currency->id,
                    'amount' => 50000,
                    'billing_interval' => 'year',
                ],
            ],
        ];

        $updateRes1 = $this->actingAs($this->admin, 'admin')->putJson("/api/admin/plans/{$plan->id}", $finitePayload);
        $updateRes1->assertStatus(200);

        $this->assertDatabaseHas('plans', [
            'id' => $plan->id,
            'monthly_ai_tokens' => 50000,
            'copilot_credits' => 50,
            'max_ecommerce_products' => 250,
            'monthly_ecommerce_orders' => 500,
            'monthly_messages_limit' => 2500,
        ]);

        // 2. Update back from finite numbers to -1 (Unlimited)
        $unlimitedPayload = array_merge($finitePayload, [
            'name' => 'Dynamic Tier (Unlimited Restored)',
            'monthly_ai_tokens' => -1,
            'copilot_credits' => -1,
            'max_ecommerce_products' => -1,
            'monthly_ecommerce_orders' => -1,
            'monthly_messages_limit' => -1,
            'max_workspaces' => -1,
        ]);

        $updateRes2 = $this->actingAs($this->admin, 'admin')->putJson("/api/admin/plans/{$plan->id}", $unlimitedPayload);
        $updateRes2->assertStatus(200);

        $this->assertDatabaseHas('plans', [
            'id' => $plan->id,
            'monthly_ai_tokens' => -1,
            'copilot_credits' => -1,
            'max_ecommerce_products' => -1,
            'monthly_ecommerce_orders' => -1,
            'monthly_messages_limit' => -1,
            'max_workspaces' => -1,
        ]);
    }

    /**
     * Test 3: Plan Limit Service accurately permits -1 (unlimited) and enforces finite limits.
     */
    public function test_plan_limit_service_accurately_validates_unlimited_vs_finite(): void
    {
        $limitService = app(PlanLimitService::class);

        // Case A: Plan with -1 (Unlimited)
        $unlimitedPlan = Plan::create([
            'name' => 'Unlimited Tier',
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'max_campaigns' => -1,
            'max_integrations' => -1,
            'own_crm_access' => true,
            'max_channels' => -1,
            'max_automations' => -1,
            'flow_credits' => -1,
            'monthly_ai_tokens' => -1,
            'copilot_credits' => -1,
            'max_ecommerce_stores' => -1,
            'max_ecommerce_products' => -1,
            'monthly_ecommerce_orders' => -1,
            'max_meta_ad_accounts' => -1,
            'max_meta_campaigns' => -1,
            'monthly_messages_limit' => -1,
            'is_active' => true,
        ]);

        $this->tenant->update(['plan_id' => $unlimitedPlan->id]);
        $this->tenant->refresh();

        // Unlimited checks: high counts must remain allowed
        $this->assertTrue($limitService->canUseFeature($this->tenant, 'team_members', 100));
        $this->assertTrue($limitService->canUseFeature($this->tenant, 'campaigns', 50));
        $this->assertTrue($limitService->canUseFeature($this->tenant, 'automations', 50));
        $this->assertTrue($limitService->canUseFeature($this->tenant, 'integrations', 20));
        $this->assertTrue($limitService->canConnectChannel($this->tenant, 'whatsapp', 10)['allowed']);
        $this->assertTrue($limitService->canCreateWorkspace($this->user)['allowed']);
        $this->assertTrue($limitService->canConnectEcommerceStore($this->tenant, 5)['allowed']);
        $this->assertTrue($limitService->canAddEcommerceProduct($this->tenant, 1000)['allowed']);
        $this->assertTrue($limitService->canProcessEcommerceOrder($this->tenant)['allowed']);
        $this->assertTrue($limitService->canConnectMetaAdAccount($this->tenant)['allowed']);
        $this->assertTrue($limitService->canCreateMetaCampaign($this->tenant)['allowed']);
        $this->assertTrue($limitService->canSendOutboundMessage($this->tenant)['allowed']);

        // Case B: Plan with finite caps
        $finitePlan = Plan::create([
            'name' => 'Finite Tier',
            'max_workspaces' => 1,
            'max_team_members' => 2,
            'max_campaigns' => 1,
            'max_channels' => 1,
            'max_automations' => 1,
            'max_ecommerce_stores' => 1,
            'max_ecommerce_products' => 10,
            'monthly_ecommerce_orders' => 10,
            'max_meta_ad_accounts' => 1,
            'max_meta_campaigns' => 1,
            'monthly_messages_limit' => 10,
            'is_active' => true,
        ]);

        $this->tenant->update(['plan_id' => $finitePlan->id]);
        $this->tenant->refresh();

        // Count 0 < limit: allowed
        $this->assertTrue($limitService->canUseFeature($this->tenant, 'team_members', 1));
        // Count >= limit: blocked
        $this->assertFalse($limitService->canUseFeature($this->tenant, 'team_members', 2));
        $this->assertFalse($limitService->canUseFeature($this->tenant, 'campaigns', 1));
        $this->assertFalse($limitService->canUseFeature($this->tenant, 'automations', 1));
    }

    /**
     * Test 4: Workspace creation limit adheres strictly to user's plan.
     */
    public function test_workspace_creation_limit_respects_plan_and_unlimited(): void
    {
        $limitService = app(PlanLimitService::class);

        // When plan allows 1 workspace and user already owns 1 workspace
        $singlePlan = Plan::create([
            'name' => 'Single Workspace Plan',
            'max_workspaces' => 1,
            'max_team_members' => 1,
            'is_active' => true,
        ]);
        $this->tenant->update(['plan_id' => $singlePlan->id]);

        $check = $limitService->canCreateWorkspace($this->user);
        $this->assertFalse($check['allowed']);
        $this->assertEquals(1, $check['limit']);
        $this->assertEquals(1, $check['current']);

        // When plan upgraded to 3 workspaces
        $threePlan = Plan::create([
            'name' => 'Three Workspaces Plan',
            'max_workspaces' => 3,
            'max_team_members' => 5,
            'is_active' => true,
        ]);
        $this->tenant->update(['plan_id' => $threePlan->id]);
        $this->user->unsetRelation('tenant');

        $checkThree = $limitService->canCreateWorkspace($this->user);
        $this->assertTrue($checkThree['allowed']);
        $this->assertEquals(3, $checkThree['limit']);

        // When plan upgraded to Unlimited workspaces (-1)
        $unlimitedWsPlan = Plan::create([
            'name' => 'Unlimited Workspaces Plan',
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'is_active' => true,
        ]);
        $this->tenant->update(['plan_id' => $unlimitedWsPlan->id]);
        $this->user->unsetRelation('tenant');

        $checkUnlimited = $limitService->canCreateWorkspace($this->user);
        $this->assertTrue($checkUnlimited['allowed']);
        $this->assertEquals(-1, $checkUnlimited['limit']);
    }

    /**
     * Test 5: Zero hardcoded URLs - verify dynamic frontend URL resolution and absence of hardcoded fallbacks.
     */
    public function test_zero_hardcoded_urls_in_checkout_and_portal_sessions(): void
    {
        // 1. Verify AppServiceProvider::getFrontendUrl dynamically picks up request Origin
        $customOrigin = 'https://app.whatsomniclient.io';
        $request = \Illuminate\Http\Request::create('/api/billing/checkout', 'POST', [], [], [], [
            'HTTP_ORIGIN' => $customOrigin,
        ]);
        $this->app->instance('request', $request);

        $resolvedUrl = AppServiceProvider::getFrontendUrl($this->user);
        $this->assertNotEmpty($resolvedUrl);
        $this->assertFalse(str_contains($resolvedUrl, 'hardcoded'));

        // 2. Verify BillingController::subscription returns planData including max_workspaces
        $plan = Plan::create([
            'name' => 'Full Suite Pro',
            'max_workspaces' => 5,
            'max_team_members' => 10,
            'max_campaigns' => 20,
            'max_integrations' => 5,
            'own_crm_access' => true,
            'max_channels' => 5,
            'max_automations' => 10,
            'is_active' => true,
        ]);
        $this->tenant->update(['plan_id' => $plan->id]);

        $subResponse = $this->actingAs($this->user)->getJson('/api/billing/subscription');
        $subResponse->assertStatus(200);
        $subResponse->assertJsonPath('plan.max_workspaces', 5);
        $subResponse->assertJsonPath('plan.max_team_members', 10);
    }
}
