<?php

namespace Tests\Feature;

use App\Models\Flow;
use App\Models\MetaAd;
use App\Models\MetaAdAccount;
use App\Models\MetaAdLead;
use App\Models\MetaAdSet;
use App\Models\MetaCampaign;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PlanLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanMetaAdsLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected Plan $plan;
    protected Tenant $tenant;
    protected User $user;
    protected PlanLimitService $limitService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->limitService = app(PlanLimitService::class);

        $this->plan = Plan::create([
            'name' => 'Meta Starter Plan',
            'trial_days' => 14,
            'max_team_members' => 5,
            'max_campaigns' => 5,
            'max_integrations' => 5,
            'own_crm_access' => true,
            'max_channels' => 3,
            'max_automations' => 5,
            'flow_credits' => 50,
            'monthly_ai_tokens' => 50000,
            'max_meta_ad_accounts' => 1,
            'max_meta_campaigns' => 1,
            'has_click_to_whatsapp_ads' => false,
            'has_meta_lead_sync' => false,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Growth',
            'plan_id' => $this->plan->id,
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Alice',
            'last_name' => 'Marketer',
            'email' => 'alice@growth.test',
            'password' => bcrypt('password123'),
            'role' => 'admin',
        ]);
    }

    public function test_meta_ad_accounts_limit_blocks_when_cap_reached(): void
    {
        // 1st connection should succeed
        $response1 = $this->actingAs($this->user)->postJson('/api/meta-ads/accounts', [
            'meta_ad_account_id' => 'act_11111111',
            'account_name' => 'Primary Ad Account',
            'currency' => 'USD',
            'timezone_name' => 'UTC',
        ]);
        $response1->assertStatus(200);
        $this->assertDatabaseHas('meta_ad_accounts', [
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_11111111',
        ]);

        // 2nd connection should be blocked because limit is 1
        $response2 = $this->actingAs($this->user)->postJson('/api/meta-ads/accounts', [
            'meta_ad_account_id' => 'act_22222222',
            'account_name' => 'Secondary Ad Account',
            'currency' => 'USD',
            'timezone_name' => 'UTC',
        ]);
        $response2->assertStatus(403);
        $response2->assertJsonFragment([
            'code' => 'MAX_META_AD_ACCOUNTS_LIMIT_REACHED',
        ]);

        // Upgrading plan to unlimited (-1) should allow connection
        $this->plan->update(['max_meta_ad_accounts' => -1]);
        $response3 = $this->actingAs($this->user)->postJson('/api/meta-ads/accounts', [
            'meta_ad_account_id' => 'act_22222222',
            'account_name' => 'Secondary Ad Account',
            'currency' => 'USD',
            'timezone_name' => 'UTC',
        ]);
        $response3->assertStatus(200);
    }

    public function test_meta_campaigns_limit_blocks_when_cap_reached(): void
    {
        $account = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_test_campaign',
            'account_name' => 'Test Account',
            'currency' => 'USD',
            'timezone_name' => 'UTC',
            'is_default' => true,
        ]);

        // 1st active campaign should succeed
        $response1 = $this->actingAs($this->user)->postJson('/api/meta-ads/campaigns', [
            'meta_ad_account_id' => $account->id,
            'name' => 'First Campaign',
            'objective' => 'OUTCOME_TRAFFIC',
            'budget_mode' => 'ABO',
            'status' => 'ACTIVE',
            'destination_type' => 'WEBSITE',
            'primary_text' => 'Check out our product',
            'headline' => 'Special Offer',
            'cta_type' => 'LEARN_MORE',
        ]);
        $response1->assertStatus(201);

        // 2nd active campaign should be blocked by plan limit (max_meta_campaigns = 1)
        $response2 = $this->actingAs($this->user)->postJson('/api/meta-ads/campaigns', [
            'meta_ad_account_id' => $account->id,
            'name' => 'Second Campaign',
            'objective' => 'OUTCOME_TRAFFIC',
            'budget_mode' => 'ABO',
            'status' => 'ACTIVE',
            'destination_type' => 'WEBSITE',
            'primary_text' => 'Another campaign',
            'headline' => 'Another Offer',
            'cta_type' => 'LEARN_MORE',
        ]);
        $response2->assertStatus(403);
        $response2->assertJsonFragment([
            'code' => 'MAX_META_CAMPAIGNS_LIMIT_REACHED',
        ]);

        // Creating as DRAFT should still be allowed
        $responseDraft = $this->actingAs($this->user)->postJson('/api/meta-ads/campaigns', [
            'meta_ad_account_id' => $account->id,
            'name' => 'Draft Campaign',
            'objective' => 'OUTCOME_TRAFFIC',
            'budget_mode' => 'ABO',
            'status' => 'DRAFT',
            'destination_type' => 'WEBSITE',
            'primary_text' => 'Draft ad',
            'headline' => 'Draft Offer',
            'cta_type' => 'LEARN_MORE',
        ]);
        $responseDraft->assertStatus(201);
        $draftId = $responseDraft->json('campaign.id');

        // But publishing draft to ACTIVE should be blocked by cap
        $responsePublish = $this->actingAs($this->user)->postJson("/api/meta-ads/campaigns/{$draftId}/publish", [
            'status' => 'ACTIVE',
        ]);
        $responsePublish->assertStatus(403);
        $responsePublish->assertJsonFragment([
            'code' => 'MAX_META_CAMPAIGNS_LIMIT_REACHED',
        ]);
    }

    public function test_click_to_whatsapp_ads_gated_by_plan(): void
    {
        $account = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_test_ctwa',
            'account_name' => 'CTWA Account',
            'currency' => 'USD',
            'timezone_name' => 'UTC',
            'is_default' => true,
        ]);

        $flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Inbound Ad Flow',
            'trigger_type' => 'inbound_message',
            'status' => 'published',
        ]);

        // Attempting to create campaign with destination_type='WHATSAPP' should be blocked
        $responseBlocked = $this->actingAs($this->user)->postJson('/api/meta-ads/campaigns', [
            'meta_ad_account_id' => $account->id,
            'name' => 'CTWA Campaign',
            'objective' => 'MESSAGES',
            'budget_mode' => 'ABO',
            'status' => 'DRAFT',
            'destination_type' => 'WHATSAPP',
            'linked_flow_id' => $flow->id,
            'primary_text' => 'Chat with us on WhatsApp',
            'headline' => 'Instant Support',
            'cta_type' => 'SEND_WHATSAPP_MESSAGE',
        ]);
        $responseBlocked->assertStatus(403);
        $responseBlocked->assertJsonFragment([
            'code' => 'CLICK_TO_WHATSAPP_ADS_NOT_IN_PLAN',
        ]);

        // Unlock CTWA feature in plan
        $this->plan->update(['has_click_to_whatsapp_ads' => true]);

        $responseAllowed = $this->actingAs($this->user)->postJson('/api/meta-ads/campaigns', [
            'meta_ad_account_id' => $account->id,
            'name' => 'CTWA Campaign',
            'objective' => 'MESSAGES',
            'budget_mode' => 'ABO',
            'status' => 'DRAFT',
            'destination_type' => 'WHATSAPP',
            'linked_flow_id' => $flow->id,
            'primary_text' => 'Chat with us on WhatsApp',
            'headline' => 'Instant Support',
            'cta_type' => 'SEND_WHATSAPP_MESSAGE',
        ]);
        $responseAllowed->assertStatus(201);
    }

    public function test_meta_lead_sync_gated_by_plan(): void
    {
        // When has_meta_lead_sync is false, getLeads should be blocked
        $responseBlocked = $this->actingAs($this->user)->getJson('/api/meta-ads/leads');
        $responseBlocked->assertStatus(403);
        $responseBlocked->assertJsonFragment([
            'code' => 'META_LEAD_SYNC_NOT_IN_PLAN',
        ]);

        // When has_meta_lead_sync is true, getLeads should succeed
        $this->plan->update(['has_meta_lead_sync' => true]);
        $responseAllowed = $this->actingAs($this->user)->getJson('/api/meta-ads/leads');
        $responseAllowed->assertStatus(200);
    }

    public function test_billing_subscription_exposes_meta_ads_limits(): void
    {
        MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_test_billing',
            'account_name' => 'Billing Account',
            'currency' => 'USD',
            'timezone_name' => 'UTC',
            'is_default' => true,
        ]);

        $response = $this->actingAs($this->user)->getJson('/api/billing/subscription');
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'plan' => [
                'max_meta_ad_accounts',
                'max_meta_campaigns',
                'has_click_to_whatsapp_ads',
                'has_meta_lead_sync',
            ],
            'meta_ads_limits' => [
                'ad_accounts' => [
                    'limit',
                    'used',
                    'is_unlimited',
                ],
                'campaigns' => [
                    'limit',
                    'used',
                    'is_unlimited',
                ],
                'has_click_to_whatsapp_ads',
                'has_meta_lead_sync',
            ],
        ]);

        $metaLimits = $response->json('meta_ads_limits');
        $this->assertEquals(1, $metaLimits['ad_accounts']['limit']);
        $this->assertEquals(1, $metaLimits['ad_accounts']['used']);
        $this->assertFalse($metaLimits['has_click_to_whatsapp_ads']);
        $this->assertFalse($metaLimits['has_meta_lead_sync']);
    }
}
