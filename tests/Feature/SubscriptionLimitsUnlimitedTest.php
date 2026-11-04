<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Admin;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Plan;
use App\Models\Currency;
use App\Models\ChannelConnection;
use App\Models\Workspace;
use App\Services\PlanLimitService;
use App\Services\AIProviderService;
use Illuminate\Foundation\Testing\RefreshDatabase;

class SubscriptionLimitsUnlimitedTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected Currency $currency;
    protected Plan $unlimitedPlan;
    protected Plan $cappedPlan;
    protected Tenant $unlimitedTenant;
    protected User $unlimitedUser;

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
        ]);
        $this->currency->update(['is_active' => true]);

        $this->unlimitedPlan = Plan::create([
            'name' => 'Unlimited Enterprise Tier',
            'description' => 'Completely unlimited limits across all metrics',
            'trial_days' => 14,
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'max_campaigns' => -1,
            'max_integrations' => -1,
            'allowed_integrations' => ['google_sheets', 'ecommerce', 'meetings', 'crm', 'webhooks'],
            'own_crm_access' => true,
            'max_channels' => -1,
            'allowed_channels' => [
                'whatsapp' => -1,
                'whatsapp_baileys' => -1,
                'telegram' => -1,
                'instagram' => -1,
                'messenger' => -1,
                'sms' => -1,
                'email' => -1,
                'live_chat' => -1,
            ],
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
            'has_flow_templates' => true,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->cappedPlan = Plan::create([
            'name' => 'Capped Basic Tier',
            'description' => 'Strict limit of 1 channel, 1 member',
            'trial_days' => 7,
            'max_workspaces' => 1,
            'max_team_members' => 1,
            'max_campaigns' => 2,
            'max_integrations' => 1,
            'allowed_integrations' => ['google_sheets'],
            'own_crm_access' => false,
            'max_channels' => 1,
            'allowed_channels' => [
                'whatsapp' => 1,
            ],
            'max_automations' => 2,
            'flow_credits' => 10,
            'monthly_ai_tokens' => 1000,
            'sort_order' => 2,
            'is_active' => true,
        ]);

        $this->unlimitedTenant = Tenant::create([
            'company_name' => 'Unlimited Enterprise Inc',
            'plan_id' => $this->unlimitedPlan->id,
            'status' => 'active',
            'onboarding_step' => 'complete',
        ]);

        $this->unlimitedUser = User::create([
            'tenant_id' => $this->unlimitedTenant->id,
            'first_name' => 'Unlimited',
            'last_name' => 'Owner',
            'email' => 'owner@unlimited.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    public function test_superadmin_can_create_plan_with_unlimited_minus_one_limits(): void
    {
        $payload = [
            'name' => 'All Unlimited Global Plan',
            'description' => 'Plan with -1 values for all resources',
            'trial_days' => 30,
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'max_campaigns' => -1,
            'max_integrations' => -1,
            'allowed_integrations' => ['google_sheets', 'ecommerce', 'meetings'],
            'own_crm_access' => true,
            'max_channels' => -1,
            'allowed_channels' => [
                'whatsapp' => -1,
                'whatsapp_baileys' => -1,
                'telegram' => -1,
            ],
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
            'has_flow_templates' => true,
            'sort_order' => 99,
            'is_active' => true,
            'prices' => [
                [
                    'currency_id' => $this->currency->id,
                    'amount' => 19900,
                    'billing_interval' => 'month',
                ],
                [
                    'currency_id' => $this->currency->id,
                    'amount' => 199000,
                    'billing_interval' => 'year',
                ],
            ],
        ];

        $res = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/plans', $payload);

        $res->assertStatus(201);

        $plan = Plan::where('name', 'All Unlimited Global Plan')->first();
        $this->assertNotNull($plan);
        $this->assertEquals(-1, $plan->max_workspaces);
        $this->assertEquals(-1, $plan->max_team_members);
        $this->assertEquals(-1, $plan->max_campaigns);
        $this->assertEquals(-1, $plan->max_channels);
        $this->assertEquals(-1, $plan->max_integrations);
        $this->assertEquals(-1, $plan->max_automations);
        $this->assertEquals(-1, $plan->flow_credits);
        $this->assertEquals(-1, $plan->monthly_ai_tokens);
        $this->assertEquals(-1, $plan->allowed_channels['whatsapp']);
        $this->assertEquals(-1, $plan->allowed_channels['whatsapp_baileys']);
        $this->assertEquals(-1, $plan->allowed_channels['telegram']);
    }

    public function test_superadmin_can_update_existing_plan_to_unlimited_minus_one_limits(): void
    {
        $payload = [
            'name' => 'Capped Tier Now Unlimited',
            'description' => 'Upgraded to unlimited',
            'trial_days' => 14,
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'max_campaigns' => -1,
            'max_integrations' => -1,
            'allowed_integrations' => ['google_sheets'],
            'own_crm_access' => true,
            'max_channels' => -1,
            'allowed_channels' => [
                'whatsapp' => -1,
                'whatsapp_baileys' => -1,
            ],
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
            'has_flow_templates' => true,
            'sort_order' => 2,
            'is_active' => true,
            'prices' => [
                [
                    'currency_id' => $this->currency->id,
                    'amount' => 4900,
                    'billing_interval' => 'month',
                ],
                [
                    'currency_id' => $this->currency->id,
                    'amount' => 49000,
                    'billing_interval' => 'year',
                ],
            ],
        ];

        $res = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/plans/{$this->cappedPlan->id}", $payload);

        $res->assertStatus(200);

        $this->cappedPlan->refresh();
        $this->assertEquals(-1, $this->cappedPlan->max_channels);
        $this->assertEquals(-1, $this->cappedPlan->max_workspaces);
        $this->assertEquals(-1, $this->cappedPlan->max_team_members);
        $this->assertEquals(-1, $this->cappedPlan->max_campaigns);
        $this->assertEquals(-1, $this->cappedPlan->max_integrations);
        $this->assertEquals(-1, $this->cappedPlan->max_automations);
        $this->assertEquals(-1, $this->cappedPlan->flow_credits);
        $this->assertEquals(-1, $this->cappedPlan->monthly_ai_tokens);
        $this->assertEquals(-1, $this->cappedPlan->allowed_channels['whatsapp']);
    }

    public function test_plan_limit_service_allows_unlimited_channel_connections(): void
    {
        $planLimitService = app(PlanLimitService::class);

        // Even with 0, 5, 20 existing channels, unlimited plan must always allow
        $check1 = $planLimitService->canConnectChannel($this->unlimitedTenant, 'whatsapp');
        $this->assertTrue($check1['allowed']);

        // Create 5 WhatsApp channels
        for ($i = 1; $i <= 5; $i++) {
            ChannelConnection::create([
                'tenant_id' => $this->unlimitedTenant->id,
                'channel_type' => 'whatsapp',
                'name' => "WhatsApp Line {$i}",
                'status' => 'connected',
                'credentials' => ['phone_number_id' => "1000{$i}"],
            ]);
        }

        // 6th WhatsApp channel check must still be allowed
        $check2 = $planLimitService->canConnectChannel($this->unlimitedTenant, 'whatsapp');
        $this->assertTrue($check2['allowed']);

        // WhatsApp Baileys must also be allowed
        $checkBaileys = $planLimitService->canConnectChannel($this->unlimitedTenant, 'whatsapp_baileys');
        $this->assertTrue($checkBaileys['allowed']);
    }

    public function test_plan_limit_service_allows_all_unlimited_features(): void
    {
        $planLimitService = app(PlanLimitService::class);

        $features = [
            'team_members',
            'campaigns',
            'integrations',
            'channels',
            'automations',
            'flow_credits',
            'workspaces',
            'monthly_ai_tokens',
            'ecommerce_stores',
            'ecommerce_products',
            'meta_ad_accounts',
            'meta_campaigns',
        ];

        foreach ($features as $feature) {
            $this->assertTrue(
                $planLimitService->canUseFeature($this->unlimitedTenant, $feature),
                "Feature {$feature} should be allowed on unlimited plan"
            );
        }

        // Workspaces limit check
        $wsCheck = $planLimitService->canCreateWorkspace($this->unlimitedUser);
        $this->assertTrue($wsCheck['allowed']);
    }

    public function test_tenant_model_getters_return_minus_one_for_unlimited(): void
    {
        $this->assertEquals(-1, $this->unlimitedTenant->getMaxChannelsLimit());
        $this->assertEquals(-1, $this->unlimitedTenant->getMaxTeamMembersLimit());
        $this->assertEquals(-1, $this->unlimitedTenant->getMaxCampaignsLimit());
        $this->assertEquals(-1, $this->unlimitedTenant->getMaxAutomationsLimit());
        $this->assertEquals(-1, $this->unlimitedTenant->getMaxIntegrationsLimit());
        $this->assertEquals(-1, $this->unlimitedTenant->getMaxWorkspacesLimit());
        $this->assertEquals(-1, $this->unlimitedTenant->getFlowCreditsLimit());
        $this->assertEquals(-1, $this->unlimitedTenant->getMonthlyAiTokensLimit());
    }

    public function test_billing_controller_flow_credits_payload_for_unlimited_plan(): void
    {
        $res = $this->actingAs($this->unlimitedUser, 'sanctum')
            ->getJson('/api/billing/subscription');

        $res->assertStatus(200);
        $flowCredits = $res->json('flow_credits');
        $this->assertNotNull($flowCredits);
        $this->assertTrue($flowCredits['is_unlimited']);
        $this->assertEquals(-1, $flowCredits['max_credits']);
        $this->assertEquals(-1, $flowCredits['remaining_credits']);
    }

    public function test_ai_provider_service_permits_execution_with_unlimited_tokens(): void
    {
        $aiService = app(AIProviderService::class);
        $safeguardCheck = $aiService->checkSafeguards($this->unlimitedTenant->id);
        $this->assertFalse($safeguardCheck['blocked'] ?? false, 'Unlimited tenant should never be blocked by AI token allowance');
    }

    public function test_capped_plan_still_enforces_limits_strictly(): void
    {
        $planLimitService = app(PlanLimitService::class);

        $cappedTenant = Tenant::create([
            'company_name' => 'Capped Co',
            'plan_id' => $this->cappedPlan->id,
            'status' => 'active',
            'onboarding_step' => 'complete',
        ]);

        // Channel 1 is allowed
        $check1 = $planLimitService->canConnectChannel($cappedTenant, 'whatsapp');
        $this->assertTrue($check1['allowed']);

        // Create 1 WhatsApp channel
        ChannelConnection::create([
            'tenant_id' => $cappedTenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsApp Line 1',
            'status' => 'connected',
            'credentials' => ['phone_number_id' => '20001'],
        ]);

        // Channel 2 must be blocked
        $check2 = $planLimitService->canConnectChannel($cappedTenant, 'whatsapp');
        $this->assertFalse($check2['allowed']);
        $this->assertEquals('CHANNEL_CAP_REACHED', $check2['code']);
    }
}
