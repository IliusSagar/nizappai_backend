<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\TenantUserMembership;
use App\Models\User;
use App\Services\PlanLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SubscriptionPlansAndCurrenciesDeepAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $adminRole;
    protected Currency $defaultCurrency;
    protected Currency $secondaryCurrency;
    protected Plan $starterPlan;
    protected Plan $unlimitedPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = AdminRole::create([
            'name' => 'Super Admin',
            'permissions' => ['*'],
        ]);

        $this->admin = Admin::create([
            'role_id' => $this->adminRole->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'superadmin@whatsomni.com',
            'password' => Hash::make('AdminSecret123!'),
            'status' => 'active',
        ]);

        // Configure mock gateways in platform settings
        PlatformSetting::updateOrCreate(
            ['key' => 'payment_gateways_config'],
            ['value' => [
                'active_gateway' => 'stripe',
                'gateways' => [
                    'stripe' => [
                        'enabled' => true,
                        'mode' => 'test',
                        'publishable_key' => 'pk_test_mock_123',
                        'secret_key' => 'sk_test_mock_123',
                        'webhook_secret' => 'whsec_test_mock_123',
                    ],
                    'razorpay' => [
                        'enabled' => true,
                        'mode' => 'test',
                        'key_id' => 'rzp_test_123',
                        'key_secret' => 'rzp_secret_123',
                    ],
                    'paystack' => [
                        'enabled' => true,
                        'mode' => 'test',
                        'public_key' => 'pk_test_123',
                        'secret_key' => 'sk_test_123',
                    ],
                ]
            ]]
        );

        $this->defaultCurrency = Currency::updateOrCreate(
            ['code' => 'USD'],
            [
                'symbol' => '$',
                'name' => 'US Dollar',
                'payment_gateway' => 'stripe',
                'is_active' => true,
                'is_default' => true,
            ]
        );

        $this->secondaryCurrency = Currency::updateOrCreate(
            ['code' => 'EUR'],
            [
                'symbol' => '€',
                'name' => 'Euro',
                'payment_gateway' => 'stripe',
                'is_active' => true,
                'is_default' => false,
            ]
        );

        Currency::whereNotIn('code', ['USD', 'EUR'])->update(['is_active' => false]);

        // Starter Plan with 7 trial days and granular limits
        $this->starterPlan = Plan::create([
            'name' => 'Starter Tier',
            'description' => 'Starter plan with 7-day trial and strict quotas',
            'trial_days' => 7,
            'max_workspaces' => 2,
            'max_team_members' => 3,
            'max_campaigns' => 5,
            'max_integrations' => 3,
            'allowed_integrations' => ['google_sheets', 'shopify'],
            'own_crm_access' => true,
            'max_channels' => 2,
            'allowed_channels' => ['whatsapp' => 1, 'telegram' => 1],
            'max_automations' => 4,
            'flow_credits' => 25,
            'copilot_credits' => 50,
            'monthly_ai_tokens' => 50000,
            'has_flow_templates' => true,
            'max_ecommerce_stores' => 1,
            'max_ecommerce_products' => 50,
            'monthly_ecommerce_orders' => 100,
            'has_abandoned_cart_recovery' => true,
            'has_whatsapp_checkout' => false,
            'max_meta_ad_accounts' => 1,
            'max_meta_campaigns' => 2,
            'has_click_to_whatsapp_ads' => true,
            'has_meta_lead_sync' => true,
            'monthly_messages_limit' => 1000,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        PlanPrice::create([
            'plan_id' => $this->starterPlan->id,
            'currency_id' => $this->defaultCurrency->id,
            'amount' => 1900,
            'billing_interval' => 'month',
            'stripe_price_id' => 'price_starter_usd_month',
        ]);
        PlanPrice::create([
            'plan_id' => $this->starterPlan->id,
            'currency_id' => $this->defaultCurrency->id,
            'amount' => 19000,
            'billing_interval' => 'year',
            'stripe_price_id' => 'price_starter_usd_year',
        ]);
        PlanPrice::create([
            'plan_id' => $this->starterPlan->id,
            'currency_id' => $this->secondaryCurrency->id,
            'amount' => 1800,
            'billing_interval' => 'month',
            'stripe_price_id' => 'price_starter_eur_month',
        ]);
        PlanPrice::create([
            'plan_id' => $this->starterPlan->id,
            'currency_id' => $this->secondaryCurrency->id,
            'amount' => 18000,
            'billing_interval' => 'year',
            'stripe_price_id' => 'price_starter_eur_year',
        ]);

        // Unlimited Plan with -1 on all resources
        $this->unlimitedPlan = Plan::create([
            'name' => 'Unlimited Enterprise',
            'description' => 'Uncapped enterprise tier with 30-day trial',
            'trial_days' => 30,
            'max_workspaces' => -1,
            'max_team_members' => -1,
            'max_campaigns' => -1,
            'max_integrations' => -1,
            'allowed_integrations' => null,
            'own_crm_access' => true,
            'max_channels' => -1,
            'allowed_channels' => null,
            'max_automations' => -1,
            'flow_credits' => -1,
            'copilot_credits' => -1,
            'monthly_ai_tokens' => -1,
            'has_flow_templates' => true,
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
            'sort_order' => 2,
            'is_active' => true,
        ]);

        PlanPrice::create([
            'plan_id' => $this->unlimitedPlan->id,
            'currency_id' => $this->defaultCurrency->id,
            'amount' => 9900,
            'billing_interval' => 'month',
            'stripe_price_id' => 'price_unlimited_usd_month',
        ]);
        PlanPrice::create([
            'plan_id' => $this->unlimitedPlan->id,
            'currency_id' => $this->defaultCurrency->id,
            'amount' => 99000,
            'billing_interval' => 'year',
            'stripe_price_id' => 'price_unlimited_usd_year',
        ]);
        PlanPrice::create([
            'plan_id' => $this->unlimitedPlan->id,
            'currency_id' => $this->secondaryCurrency->id,
            'amount' => 9500,
            'billing_interval' => 'month',
            'stripe_price_id' => 'price_unlimited_eur_month',
        ]);
        PlanPrice::create([
            'plan_id' => $this->unlimitedPlan->id,
            'currency_id' => $this->secondaryCurrency->id,
            'amount' => 95000,
            'billing_interval' => 'year',
            'stripe_price_id' => 'price_unlimited_eur_year',
        ]);
    }

    /**
     * 1. Test Registration dynamically assigns starter plan and uses exact trial_days from admin panel.
     */
    public function test_registration_assigns_plan_and_uses_exact_trial_days_from_admin_panel(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'first_name' => 'Alice',
            'last_name' => 'Merchant',
            'email' => 'alice@merchant.test',
            'company_name' => 'Alice Global Store',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $this->assertContains($response->getStatusCode(), [200, 201]);

        $tenant = Tenant::where('company_name', 'Alice Global Store')->first();
        $this->assertNotNull($tenant);

        // Check plan was linked to the starter plan (sort_order 1)
        $this->assertEquals($this->starterPlan->id, $tenant->plan_id);
        $this->assertEquals('trial', $tenant->status);

        // Check trial ends in exactly 7 days (not hardcoded 14 days!)
        $this->assertNotNull($tenant->trial_ends_at);
        $daysDiff = (int) round(now()->diffInDays($tenant->trial_ends_at, false));
        $this->assertEquals(7, $daysDiff);

        // Verify onTrial and isTrialExpired
        $this->assertTrue($tenant->onTrial());
        $this->assertFalse($tenant->isTrialExpired());
    }

    /**
     * 2. Test Super Admin updating plan trial_days reactively updates active trialing tenants.
     */
    public function test_updating_plan_trial_days_in_admin_panel_reactively_updates_active_trialing_tenants(): void
    {
        // Tenant on starter plan currently with 7 days trial
        $tenant = Tenant::create([
            'company_name' => 'Dynamic Trial Tenant',
            'plan_id' => $this->starterPlan->id,
            'status' => 'trial',
            'trial_ends_at' => now()->addDays(7),
            'onboarding_step' => 'complete',
        ]);

        // Super Admin updates Starter plan trial_days from 7 to 21
        $updateResponse = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/plans/{$this->starterPlan->id}", [
                'name' => 'Starter Tier (Updated Trial)',
                'description' => 'Updated trial days',
                'trial_days' => 21,
                'max_workspaces' => 2,
                'max_team_members' => 3,
                'max_campaigns' => 5,
                'max_integrations' => 3,
                'allowed_integrations' => ['google_sheets', 'shopify'],
                'own_crm_access' => true,
                'max_channels' => 2,
                'allowed_channels' => ['whatsapp' => 1, 'telegram' => 1],
                'max_automations' => 4,
                'flow_credits' => 25,
                'copilot_credits' => 50,
                'monthly_ai_tokens' => 50000,
                'has_flow_templates' => true,
                'max_ecommerce_stores' => 1,
                'max_ecommerce_products' => 50,
                'monthly_ecommerce_orders' => 100,
                'has_abandoned_cart_recovery' => true,
                'has_whatsapp_checkout' => false,
                'max_meta_ad_accounts' => 1,
                'max_meta_campaigns' => 2,
                'has_click_to_whatsapp_ads' => true,
                'has_meta_lead_sync' => true,
                'monthly_messages_limit' => 1000,
                'sort_order' => 1,
                'is_active' => true,
                'prices' => [
                    ['currency_id' => $this->defaultCurrency->id, 'amount' => 1900, 'billing_interval' => 'month'],
                    ['currency_id' => $this->defaultCurrency->id, 'amount' => 19000, 'billing_interval' => 'year'],
                    ['currency_id' => $this->secondaryCurrency->id, 'amount' => 1800, 'billing_interval' => 'month'],
                    ['currency_id' => $this->secondaryCurrency->id, 'amount' => 18000, 'billing_interval' => 'year'],
                ],
            ]);

        $updateResponse->assertStatus(200);

        // Verify plan updated
        $this->assertEquals(21, $this->starterPlan->fresh()->trial_days);

        // Verify tenant's trial_ends_at was reactively updated to 21 days!
        $tenant->refresh();
        $daysDiff = (int) round(now()->diffInDays($tenant->trial_ends_at, false));
        $this->assertEquals(21, $daysDiff);
    }

    /**
     * 3. Test plan with 0 trial days correctly marks trial as not active / non-trialing.
     */
    public function test_plan_with_zero_trial_days_does_not_grant_free_trial(): void
    {
        $zeroTrialPlan = Plan::create([
            'name' => 'Paid Instant Plan',
            'description' => 'No free trial allowed',
            'trial_days' => 0,
            'max_workspaces' => 1,
            'max_team_members' => 2,
            'max_campaigns' => 1,
            'max_integrations' => 1,
            'own_crm_access' => false,
            'max_channels' => 1,
            'max_automations' => 1,
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $tenant = Tenant::create([
            'company_name' => 'Zero Trial Tenant',
            'plan_id' => $zeroTrialPlan->id,
            'status' => 'trial',
            'trial_ends_at' => null,
            'onboarding_step' => 'complete',
        ]);

        $this->assertFalse($tenant->onTrial());
        $this->assertTrue($tenant->isTrialExpired());
    }

    /**
     * 4. Test each and every limit and quota is strictly enforced according to the subscription plan.
     */
    public function test_each_and_every_limit_and_quota_is_strictly_enforced(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Quota Test Tenant',
            'plan_id' => $this->starterPlan->id,
            'status' => 'active',
            'onboarding_step' => 'complete',
        ]);

        $limitService = app(PlanLimitService::class);

        // Max Workspaces: 2
        $this->assertEquals(2, $tenant->getMaxWorkspacesLimit());

        // Max Team Members: 3
        $this->assertEquals(3, $tenant->getMaxTeamMembersLimit());
        $this->assertTrue($limitService->canUseFeature($tenant, 'team_members', 2));
        $this->assertFalse($limitService->canUseFeature($tenant, 'team_members', 3));

        // Max Campaigns: 5
        $this->assertEquals(5, $tenant->getMaxCampaignsLimit());
        $this->assertTrue($limitService->canUseFeature($tenant, 'campaigns', 4));
        $this->assertFalse($limitService->canUseFeature($tenant, 'campaigns', 5));

        // Max Integrations: 3
        $this->assertEquals(3, $tenant->getMaxIntegrationsLimit());
        $this->assertTrue($limitService->canUseFeature($tenant, 'integrations', 2));
        $this->assertFalse($limitService->canUseFeature($tenant, 'integrations', 3));

        // Allowed Integrations: google_sheets & shopify allowed, hubspot blocked
        $this->assertTrue($limitService->canUseIntegration($tenant, 'google_sheets')['allowed']);
        $this->assertTrue($limitService->canUseIntegration($tenant, 'shopify')['allowed']);
        $this->assertFalse($limitService->canUseIntegration($tenant, 'hubspot')['allowed']);

        // CRM Access: true
        $this->assertTrue($limitService->canUseFeature($tenant, 'crm_access'));

        // Channels & Per-Channel Caps: whatsapp cap 1, telegram cap 1, instagram blocked
        $this->assertTrue($limitService->canConnectChannel($tenant, 'whatsapp')['allowed']);
        $this->assertTrue($limitService->canConnectChannel($tenant, 'telegram')['allowed']);
        $this->assertFalse($limitService->canConnectChannel($tenant, 'instagram')['allowed']);

        // Automations: 4
        $this->assertEquals(4, $tenant->getMaxAutomationsLimit());
        $this->assertTrue($limitService->canUseFeature($tenant, 'automations', 3));
        $this->assertFalse($limitService->canUseFeature($tenant, 'automations', 4));

        // Flow Credits: 25
        $this->assertEquals(25, $tenant->getFlowCreditsLimit());

        // Monthly AI Tokens: 50,000
        $this->assertEquals(50000, $tenant->getMonthlyAiTokensLimit());

        // E-Commerce Stores: 1
        $this->assertEquals(1, $tenant->getEcommerceStoresLimit());
        $this->assertTrue($limitService->canConnectEcommerceStore($tenant, 1)['allowed']);

        // E-Commerce Products: 50
        $this->assertEquals(50, $tenant->getEcommerceProductsLimit());
        $this->assertTrue($limitService->canAddEcommerceProduct($tenant, 1)['allowed']);

        // Monthly Ecommerce Orders: 100
        $this->assertEquals(100, $tenant->getMonthlyEcommerceOrdersLimit());

        // Abandoned Cart: true
        $this->assertTrue($limitService->canUseAbandonedCartRecovery($tenant)['allowed']);

        // WhatsApp Checkout: false (gated on starter)
        $this->assertFalse($limitService->canUseWhatsAppCheckout($tenant)['allowed']);

        // Meta Ad Accounts: 1
        $this->assertEquals(1, $tenant->getMetaAdAccountsLimit());
        $this->assertTrue($limitService->canConnectMetaAdAccount($tenant)['allowed']);

        // Meta Campaigns: 2
        $this->assertEquals(2, $tenant->getMetaCampaignsLimit());
        $this->assertTrue($limitService->canCreateMetaCampaign($tenant)['allowed']);

        // Click-to-WhatsApp Ads: true
        $this->assertTrue($limitService->canUseClickToWhatsAppAds($tenant)['allowed']);

        // Meta Lead Sync: true
        $this->assertTrue($limitService->canUseMetaLeadSync($tenant)['allowed']);

        // Monthly Outbound Messages: 1,000
        $this->assertEquals(1000, $tenant->getMonthlyMessagesLimit());
        $this->assertTrue($limitService->canSendOutboundMessage($tenant)['allowed']);
    }

    /**
     * 5. Test unlimited plan (-1) allows unlimited operations without artificial blocks.
     */
    public function test_unlimited_plan_allows_unlimited_quotas(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Unlimited Enterprise Tenant',
            'plan_id' => $this->unlimitedPlan->id,
            'status' => 'active',
            'onboarding_step' => 'complete',
        ]);

        $limitService = app(PlanLimitService::class);

        $this->assertEquals(-1, $tenant->getMaxWorkspacesLimit());
        $this->assertEquals(-1, $tenant->getMaxTeamMembersLimit());
        $this->assertEquals(-1, $tenant->getMaxCampaignsLimit());
        $this->assertEquals(-1, $tenant->getMaxChannelsLimit());
        $this->assertEquals(-1, $tenant->getMaxAutomationsLimit());
        $this->assertEquals(-1, $tenant->getEcommerceStoresLimit());
        $this->assertEquals(-1, $tenant->getEcommerceProductsLimit());
        $this->assertEquals(-1, $tenant->getMonthlyEcommerceOrdersLimit());
        $this->assertEquals(-1, $tenant->getMetaAdAccountsLimit());
        $this->assertEquals(-1, $tenant->getMetaCampaignsLimit());
        $this->assertEquals(-1, $tenant->getMonthlyMessagesLimit());

        // Large counts pass without blocking
        $this->assertTrue($limitService->canUseFeature($tenant, 'team_members', 99999));
        $this->assertTrue($limitService->canUseFeature($tenant, 'campaigns', 99999));
        $this->assertTrue($limitService->canUseFeature($tenant, 'automations', 99999));
        $this->assertTrue($limitService->canConnectEcommerceStore($tenant, 99999)['allowed']);
        $this->assertTrue($limitService->canAddEcommerceProduct($tenant, 99999)['allowed']);
        $this->assertTrue($limitService->canConnectMetaAdAccount($tenant)['allowed']);
        $this->assertTrue($limitService->canCreateMetaCampaign($tenant)['allowed']);
        $this->assertTrue($limitService->canSendOutboundMessage($tenant)['allowed']);
        $this->assertTrue($limitService->canUseWhatsAppCheckout($tenant)['allowed']);
    }

    /**
     * 6. Test Super Admin Currencies CRUD operations.
     */
    public function test_currencies_crud_and_primary_switch(): void
    {
        // 1. List
        $listRes = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/currencies');
        $listRes->assertStatus(200);
        $this->assertGreaterThanOrEqual(2, count($listRes->json('currencies')));

        // 2. Create Currency with plan_prices
        $createRes = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/currencies', [
                'code' => 'AED',
                'symbol' => 'AED',
                'name' => 'UAE Dirham',
                'payment_gateway' => 'stripe',
                'is_active' => true,
                'is_default' => false,
                'plan_prices' => [
                    ['plan_id' => $this->starterPlan->id, 'monthly_amount' => 1500, 'yearly_amount' => 15000],
                ],
            ]);
        $createRes->assertStatus(201);
        $aedId = $createRes->json('currency.id');

        $this->assertDatabaseHas('currencies', ['code' => 'AED', 'symbol' => 'AED']);
        $this->assertDatabaseHas('plan_prices', ['plan_id' => $this->starterPlan->id, 'currency_id' => $aedId, 'amount' => 1500]);

        // 3. Update Currency
        $updateRes = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/currencies/{$aedId}", [
                'name' => 'United Arab Emirates Dirham',
                'symbol' => 'AED',
            ]);
        $updateRes->assertStatus(200);
        $this->assertEquals('United Arab Emirates Dirham', Currency::find($aedId)->name);

        // 4. Switch Default Currency to EUR
        $switchRes = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/currencies/{$this->secondaryCurrency->id}", [
                'is_default' => true,
            ]);
        $switchRes->assertStatus(200);
        $this->assertTrue($this->secondaryCurrency->fresh()->is_default);
        $this->assertFalse($this->defaultCurrency->fresh()->is_default);
        $this->assertTrue($this->defaultCurrency->fresh()->is_active); // stays active
        $this->assertEquals('EUR', PlatformSetting::where('key', 'default_currency')->first()?->value);

        // 5. Delete currency with no active workspaces
        $unlinkedCurr = Currency::create([
            'code' => 'SGD',
            'symbol' => 'S$',
            'name' => 'Singapore Dollar',
            'payment_gateway' => 'stripe',
            'is_active' => false,
            'is_default' => false,
        ]);
        $deleteRes = $this->actingAs($this->admin, 'admin')
            ->deleteJson("/api/admin/currencies/{$unlinkedCurr->id}");
        $deleteRes->assertStatus(200);
        $this->assertSoftDeleted('currencies', ['id' => $unlinkedCurr->id]);
    }

    /**
     * 7. Test Currencies working with Subscription Plans API.
     */
    public function test_currencies_with_subscription_plans_api(): void
    {
        $tenant = Tenant::create([
            'name' => 'Currency Test Tenant',
            'company_name' => 'Currency Test Corp',
            'status' => 'active',
            'plan_id' => $this->starterPlan->id,
            'currency_id' => $this->defaultCurrency->id,
        ]);
        $user = User::create([
            'first_name' => 'Currency',
            'last_name' => 'User',
            'email' => 'currency_user@test.com',
            'password' => Hash::make('Secret123!'),
            'tenant_id' => $tenant->id,
            'status' => 'active',
        ]);

        // 1. Fetch plans in USD (authenticated)
        $usdRes = $this->actingAs($user)->getJson('/api/billing/plans?currency=USD');
        $usdRes->assertStatus(200);
        $usdData = $usdRes->json();
        $this->assertEquals('USD', $usdData['resolved_currency']['code']);
        
        $starterUsdPlan = collect($usdData['plans'])->firstWhere('id', $this->starterPlan->id);
        $this->assertNotNull($starterUsdPlan);
        $starterUsdPrice = collect($starterUsdPlan['prices'])->firstWhere('interval', 'month');
        $this->assertEquals(1900, $starterUsdPrice['amount']);
        $this->assertEquals('USD', $starterUsdPrice['currency_code']);

        // 2. Fetch plans in EUR (authenticated)
        $eurRes = $this->actingAs($user)->getJson('/api/billing/plans?currency=EUR');
        $eurRes->assertStatus(200);
        $eurData = $eurRes->json();
        $this->assertEquals('EUR', $eurData['resolved_currency']['code']);

        $starterEurPlan = collect($eurData['plans'])->firstWhere('id', $this->starterPlan->id);
        $this->assertNotNull($starterEurPlan);
        $starterEurPrice = collect($starterEurPlan['prices'])->firstWhere('interval', 'month');
        $this->assertEquals(1800, $starterEurPrice['amount']);
        $this->assertEquals('EUR', $starterEurPrice['currency_code']);

        // 3. Fetch public unauthenticated plans
        $publicRes = $this->getJson('/api/public/plans?currency=USD');
        $publicRes->assertStatus(200);
        $this->assertEquals('USD', $publicRes->json('resolved_currency.code'));
    }

    /**
     * 8. Test Super Admin Tenant Creation with Trial status sets exact trial_ends_at.
     */
    public function test_superadmin_tenant_creation_with_trial_status(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/tenants', [
                'company_name' => 'Admin Created Corp',
                'team_size' => '5-10',
                'industry_category' => 'Retail',
                'plan_id' => $this->starterPlan->id,
                'currency_id' => $this->defaultCurrency->id,
                'status' => 'trial',
                'first_name' => 'Charlie',
                'last_name' => 'Owner',
                'email' => 'charlie@admincreated.test',
                'password' => 'Password123!',
            ]);

        $response->assertStatus(201);

        $tenant = Tenant::where('company_name', 'Admin Created Corp')->first();
        $this->assertNotNull($tenant);
        $this->assertEquals('trial', $tenant->status);
        $this->assertNotNull($tenant->trial_ends_at);

        // Check exact 7 days from starter plan
        $daysDiff = (int) round(now()->diffInDays($tenant->trial_ends_at, false));
        $this->assertEquals(7, $daysDiff);
    }
}
