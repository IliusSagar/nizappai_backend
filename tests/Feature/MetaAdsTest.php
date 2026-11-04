<?php

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowExecution;
use App\Models\FlowVersion;
use App\Models\Message;
use App\Models\MetaAd;
use App\Models\MetaAdAccount;
use App\Models\MetaAdInsight;
use App\Models\MetaAdLead;
use App\Models\MetaAdSet;
use App\Models\MetaCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Flow\FlowTriggerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaAdsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $user;
    protected ChannelConnection $whatsappChannel;
    protected Flow $flow;
    protected FlowVersion $flowVersion;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = \App\Models\Plan::create([
            'name' => 'Enterprise Ads Plan',
            'trial_days' => 14,
            'max_team_members' => 50,
            'max_campaigns' => 50,
            'max_integrations' => 50,
            'own_crm_access' => true,
            'max_channels' => 50,
            'max_automations' => 50,
            'flow_credits' => 5000,
            'monthly_ai_tokens' => 500000,
            'max_meta_ad_accounts' => 10,
            'max_meta_campaigns' => 50,
            'has_click_to_whatsapp_ads' => true,
            'has_meta_lead_sync' => true,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'WhatsOmni Ads Corp',
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Marketing',
            'last_name' => 'Director',
            'email' => 'marketing@whatsomni.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
        ]);

        // WhatsApp Channel
        $this->whatsappChannel = ChannelConnection::create([
            'tenant_id' => $this->tenant->id,
            'channel_type' => 'whatsapp',
            'name' => 'WhatsOmni WhatsApp',
            'phone_number' => '+15551234567',
            'status' => 'active',
            'credentials' => [
                'phone_number' => '+15551234567',
            ],
        ]);

        // Flow for Click-to-WhatsApp automation
        $this->flow = Flow::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Ad Inbound Qualifier Bot',
            'trigger_type' => 'inbound_message',
            'status' => 'published',
            'is_active' => true,
        ]);

        $this->flowVersion = FlowVersion::create([
            'flow_id' => $this->flow->id,
            'version_number' => 1,
            'created_by' => $this->user->id,
            'definition' => [
                'nodes' => [
                    [
                        'id' => 'trigger_1',
                        'type' => 'trigger',
                        'data' => ['label' => 'Start Flow'],
                    ],
                ],
                'edges' => [],
            ],
            'is_published' => true,
        ]);

        $this->flow->update(['current_published_version_id' => $this->flowVersion->id]);
    }

    /**
     * 1. Test Listing of Ad Accounts and Genuine Empty State (No fabricated demo accounts)
     */
    public function test_ad_accounts_genuine_empty_state_and_listing(): void
    {
        $response = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/accounts');

        $response->assertStatus(200)
            ->assertJson([]);

        // Accessing the main index should return genuine empty state without injecting fake act_demo_
        $indexResponse = $this->actingAs($this->user)
            ->getJson('/api/meta-ads');

        $indexResponse->assertStatus(200)
            ->assertJsonStructure([
                'summary',
                'accounts',
                'active_account',
                'data',
                'flows',
                'whatsapp_channels',
            ]);

        $this->assertCount(0, $indexResponse->json('accounts'));
        $this->assertNull($indexResponse->json('active_account'));
        $this->assertEquals(0, MetaAdAccount::where('tenant_id', $this->tenant->id)->count());
    }

    /**
     * 2. Test Connecting an Ad Account via both endpoints
     */
    public function test_connect_ad_account_endpoints(): void
    {
        // Test POST /api/meta-ads/accounts
        $res1 = $this->actingAs($this->user)
            ->postJson('/api/meta-ads/accounts', [
                'meta_ad_account_id' => '1029384756',
                'account_name' => 'Scale E-Commerce Account',
                'currency' => 'USD',
                'timezone_name' => 'America/New_York',
            ]);

        $res1->assertStatus(200)
            ->assertJson([
                'message' => 'Meta Ad Account connected successfully.',
            ]);

        $this->assertDatabaseHas('meta_ad_accounts', [
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_1029384756',
            'account_name' => 'Scale E-Commerce Account',
        ]);

        // Test POST /api/meta-ads/accounts/connect
        $res2 = $this->actingAs($this->user)
            ->postJson('/api/meta-ads/accounts/connect', [
                'meta_ad_account_id' => 'act_9988776655',
                'account_name' => 'Global Brand Account',
                'currency' => 'EUR',
            ]);

        $res2->assertStatus(200);

        $this->assertDatabaseHas('meta_ad_accounts', [
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_9988776655',
        ]);
    }

    /**
     * 2b. Test Connecting an Ad Account with Meta Graph API Verification Success and Cents Conversion
     */
    public function test_connect_ad_account_with_token_verification_success(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/act_5544332211*' => Http::response([
                'id' => 'act_5544332211',
                'account_id' => '5544332211',
                'name' => 'Verified Meta Marketing Account',
                'account_status' => 1,
                'currency' => 'GBP',
                'timezone_name' => 'Europe/London',
                'spend_cap' => 1000000, // 10,000.00 GBP in cents
                'amount_spent' => 25000, // 250.00 GBP in cents
                'balance' => 4500, // 45.00 GBP in cents
                'business' => [
                    'id' => 'biz_987654321',
                    'name' => 'Global Retail Brand LLC',
                ],
            ], 200),
        ]);

        $res = $this->actingAs($this->user)
            ->postJson('/api/meta-ads/accounts', [
                'meta_ad_account_id' => '  5544332211  ',
                'account_name' => '  Verified Meta Marketing Account  ',
                'access_token' => '  EAAB_test_valid_token_xyz  ',
            ]);

        $res->assertStatus(200)
            ->assertJson([
                'message' => 'Meta Ad Account connected successfully.',
            ]);

        $this->assertDatabaseHas('meta_ad_accounts', [
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_5544332211',
            'account_name' => 'Verified Meta Marketing Account',
            'currency' => 'GBP',
            'timezone_name' => 'Europe/London',
            'account_status' => 'ACTIVE',
            'amount_spent' => 250.00,
            'balance' => 45.00,
            'spend_cap' => 10000.00,
        ]);
    }

    /**
     * 2b-2. Test Auto-Discovery of Ad Accounts from Meta Marketing API
     */
    public function test_discover_ad_accounts_from_meta(): void
    {
        // First connect one account locally
        MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_111222333',
            'account_name' => 'Already Connected Ad Account',
            'account_status' => 'ACTIVE',
            'currency' => 'USD',
            'timezone_name' => 'UTC',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/me/adaccounts*' => Http::response([
                'data' => [
                    [
                        'id' => 'act_111222333',
                        'account_id' => '111222333',
                        'name' => 'Already Connected Ad Account',
                        'account_status' => 1,
                        'currency' => 'USD',
                        'timezone_name' => 'America/New_York',
                        'spend_cap' => 500000, // $5,000.00
                        'amount_spent' => 120000, // $1,200.00
                        'balance' => 0,
                    ],
                    [
                        'id' => 'act_444555666',
                        'account_id' => '444555666',
                        'name' => 'New Discovered Account',
                        'account_status' => 1,
                        'currency' => 'EUR',
                        'timezone_name' => 'Europe/Berlin',
                        'spend_cap' => null,
                        'amount_spent' => 75000, // €750.00
                        'balance' => 2500, // €25.00
                        'business' => [
                            'id' => 'biz_euro_123',
                            'name' => 'European Commerce GmbH',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $res = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/accounts/discover?access_token=EAAB_valid_discover_token');

        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $accounts = $res->json('accounts');
        $this->assertCount(2, $accounts);

        // Account 1 should be flagged as already connected
        $this->assertEquals('act_111222333', $accounts[0]['meta_ad_account_id']);
        $this->assertTrue($accounts[0]['is_connected']);
        $this->assertEquals(1200.00, $accounts[0]['amount_spent']);
        $this->assertEquals(5000.00, $accounts[0]['spend_cap']);

        // Account 2 should be flagged as not connected yet
        $this->assertEquals('act_444555666', $accounts[1]['meta_ad_account_id']);
        $this->assertFalse($accounts[1]['is_connected']);
        $this->assertEquals(750.00, $accounts[1]['amount_spent']);
        $this->assertEquals(25.00, $accounts[1]['balance']);
        $this->assertEquals('European Commerce GmbH', $accounts[1]['business_name']);
    }

    /**
     * 2b-3. Test Live Sync of Ad Account with Meta Graph API
     */
    public function test_sync_ad_account_live_from_meta(): void
    {
        $acc = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_888999000',
            'account_name' => 'Sync Test Account',
            'account_status' => 'ACTIVE',
            'currency' => 'USD',
            'timezone_name' => 'UTC',
            'amount_spent' => 100.00,
            'balance' => 0.00,
            'access_token' => 'EAAB_sync_token_test',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/act_888999000*' => Http::response([
                'id' => 'act_888999000',
                'account_id' => '888999000',
                'name' => 'Refreshed Account Name',
                'account_status' => 2, // DISABLED
                'currency' => 'USD',
                'timezone_name' => 'America/Chicago',
                'spend_cap' => 800000, // $8,000.00
                'amount_spent' => 450000, // $4,500.00
                'balance' => 15000, // $150.00
                'disable_reason' => 1,
            ], 200),
        ]);

        $res = $this->actingAs($this->user)
            ->postJson("/api/meta-ads/accounts/{$acc->id}/sync");

        $res->assertStatus(200)
            ->assertJson([
                'message' => 'Ad Account synced successfully with Meta Marketing API.',
            ]);

        $fresh = $acc->fresh();
        $this->assertEquals('Refreshed Account Name', $fresh->account_name);
        $this->assertEquals('DISABLED', $fresh->account_status);
        $this->assertEquals(4500.00, (float) $fresh->amount_spent);
        $this->assertEquals(150.00, (float) $fresh->balance);
        $this->assertEquals(8000.00, (float) $fresh->spend_cap);
        $this->assertEquals('America/Chicago', $fresh->timezone_name);
        $this->assertNotNull($fresh->metadata['last_synced_at']);
    }

    /**
     * 2c. Test Connecting an Ad Account with Invalid Meta Token Fails Validation
     */
    public function test_connect_ad_account_with_token_verification_failure(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/act_invalid_id*' => Http::response([
                'error' => [
                    'message' => 'Invalid OAuth access token - Cannot parse access token',
                    'type' => 'OAuthException',
                    'code' => 190,
                ],
            ], 400),
        ]);

        $res = $this->actingAs($this->user)
            ->postJson('/api/meta-ads/accounts', [
                'meta_ad_account_id' => 'act_invalid_id',
                'account_name' => 'Broken Token Account',
                'access_token' => 'invalid_or_expired_token',
            ]);

        $res->assertStatus(422)
            ->assertJson([
                'message' => 'Invalid OAuth access token - Cannot parse access token',
            ]);

        $this->assertDatabaseMissing('meta_ad_accounts', [
            'meta_ad_account_id' => 'act_invalid_id',
        ]);
    }

    /**
     * 2d. Test Updating an Existing Connected Account (Upsert without duplicate rows)
     */
    public function test_connect_ad_account_upsert_existing(): void
    {
        // First connection
        $this->actingAs($this->user)
            ->postJson('/api/meta-ads/accounts', [
                'meta_ad_account_id' => 'act_7777777777',
                'account_name' => 'Initial Name',
                'currency' => 'USD',
            ])->assertStatus(200);

        // Reconnect with updated name and currency
        $this->actingAs($this->user)
            ->postJson('/api/meta-ads/accounts', [
                'meta_ad_account_id' => '7777777777',
                'account_name' => 'Updated Brand Account Name',
                'currency' => 'CAD',
            ])->assertStatus(200);

        $this->assertEquals(1, MetaAdAccount::where('tenant_id', $this->tenant->id)->where('meta_ad_account_id', 'act_7777777777')->count());
        $this->assertDatabaseHas('meta_ad_accounts', [
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_7777777777',
            'account_name' => 'Updated Brand Account Name',
            'currency' => 'CAD',
        ]);
    }

    /**
     * 2e. Test Setting an Ad Account as Default
     */
    public function test_set_default_ad_account(): void
    {
        $acc1 = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_1111111111',
            'account_name' => 'Account 1',
            'is_default' => true,
        ]);

        $acc2 = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_2222222222',
            'account_name' => 'Account 2',
            'is_default' => false,
        ]);

        $res = $this->actingAs($this->user)
            ->patchJson("/api/meta-ads/accounts/{$acc2->id}/default");

        $res->assertStatus(200)
            ->assertJson([
                'message' => 'Default Meta Ad Account updated.',
            ]);

        $this->assertTrue($acc2->fresh()->is_default);
        $this->assertFalse($acc1->fresh()->is_default);
    }

    /**
     * 2f. Test Disconnecting / Deleting an Ad Account
     */
    public function test_destroy_ad_account(): void
    {
        $acc = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_delete_me_123',
            'account_name' => 'Delete Me Account',
            'is_default' => false,
        ]);

        $res = $this->actingAs($this->user)
            ->deleteJson("/api/meta-ads/accounts/{$acc->id}");

        $res->assertStatus(200)
            ->assertJson([
                'message' => 'Meta Ad Account disconnected successfully.',
            ]);

        $this->assertDatabaseMissing('meta_ad_accounts', [
            'id' => $acc->id,
        ]);
    }

    /**
     * 3. Test Full 3-in-1 Campaign Creation Wizard (CBO + ABO)
     */
    public function test_create_campaign_wizard_with_cbo_and_linked_flow(): void
    {
        $account = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_test_123',
            'account_name' => 'Test Account',
            'is_default' => true,
        ]);

        $payload = [
            'meta_ad_account_id' => $account->id,
            'name' => 'Black Friday Flash Sale CTWA',
            'objective' => 'MESSAGES',
            'budget_mode' => 'CBO',
            'daily_budget' => 50.00,
            
            'adset_name' => 'US & EU High Intent Shoppers',
            'destination_type' => 'WHATSAPP',
            'whatsapp_phone_number' => '+15551234567',
            'optimization_goal' => 'CONVERSATIONS',
            'targeting_spec' => [
                'locations' => ['United States', 'United Kingdom', 'Germany'],
                'age_min' => 21,
                'age_max' => 55,
                'gender' => 'ALL',
                'interests' => ['Online shopping', 'E-commerce', 'WhatsApp Marketing'],
            ],
            'placements_spec' => [
                'advantage_plus' => true,
            ],

            'ad_name' => 'VIP 20% Discount Creative',
            'primary_text' => 'Unlock exclusive VIP discounts on WhatsApp now!',
            'headline' => 'Chat with our VIP Concierge',
            'description' => 'Instant response • 24/7 support',
            'cta_type' => 'SEND_WHATSAPP_MESSAGE',
            'media_urls' => ['https://images.unsplash.com/photo-1556742049-0a67c5574f73'],
            'welcome_message' => 'Hi! I saw your Black Friday ad and want my coupon.',
            'linked_flow_id' => $this->flow->id,
            'status' => 'ACTIVE',
        ];

        $response = $this->actingAs($this->user)
            ->postJson('/api/meta-ads/campaigns', $payload);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'message',
                'campaign' => [
                    'id',
                    'name',
                    'objective',
                    'budget_mode',
                    'daily_budget',
                    'meta_campaign_id',
                    'ad_sets' => [
                        '*' => [
                            'id',
                            'name',
                            'meta_ad_set_id',
                            'ads' => [
                                '*' => [
                                    'id',
                                    'name',
                                    'meta_ad_id',
                                    'linked_flow_id',
                                ]
                            ]
                        ]
                    ]
                ]
            ]);

        $this->assertDatabaseHas('meta_campaigns', [
            'tenant_id' => $this->tenant->id,
            'name' => 'Black Friday Flash Sale CTWA',
            'budget_mode' => 'CBO',
            'daily_budget' => 50.00,
            'status' => 'ACTIVE',
        ]);

        $this->assertDatabaseHas('meta_ad_sets', [
            'tenant_id' => $this->tenant->id,
            'name' => 'US & EU High Intent Shoppers',
            'destination_type' => 'WHATSAPP',
            'whatsapp_phone_number' => '+15551234567',
        ]);

        $this->assertDatabaseHas('meta_ads', [
            'tenant_id' => $this->tenant->id,
            'name' => 'VIP 20% Discount Creative',
            'headline' => 'Chat with our VIP Concierge',
            'linked_flow_id' => $this->flow->id,
        ]);
    }

    /**
     * 4. Test Dashboard Tabs: Campaigns, AdSets, Ads, and Summary Metrics
     */
    public function test_dashboard_tabs_and_insights_aggregation(): void
    {
        $account = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_test_insights',
            'account_name' => 'Insights Account',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $account->id,
            'name' => 'Spring Clearance',
            'objective' => 'MESSAGES',
            'status' => 'ACTIVE',
        ]);

        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'name' => 'Spring AdSet 1',
            'status' => 'ACTIVE',
        ]);

        $ad = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSet->id,
            'name' => 'Spring Ad 1',
            'headline' => 'Spring Discounts',
            'primary_text' => 'Up to 50% off',
            'status' => 'ACTIVE',
        ]);

        // Create Insights Telemetry
        MetaAdInsight::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $account->id,
            'meta_campaign_id' => $campaign->id,
            'meta_ad_set_id' => $adSet->id,
            'meta_ad_id' => $ad->id,
            'date' => Carbon::now()->toDateString(),
            'impressions' => 15000,
            'reach' => 12000,
            'spend' => 150.00,
            'clicks' => 450,
            'conversations_started' => 30,
            'cost_per_conversation' => 5.00,
            'leads_count' => 10,
            'purchases_count' => 4,
        ]);

        // Check Tab: campaigns
        $campRes = $this->actingAs($this->user)
            ->getJson("/api/meta-ads?tab=campaigns&ad_account_id={$account->id}");

        $campRes->assertStatus(200)
            ->assertJsonPath('summary.total_spend', 150)
            ->assertJsonPath('summary.total_conversations', 30)
            ->assertJsonPath('summary.active_campaigns_count', 1);

        // Check Tab: adsets
        $adsetRes = $this->actingAs($this->user)
            ->getJson("/api/meta-ads?tab=adsets&ad_account_id={$account->id}");

        $adsetRes->assertStatus(200);

        // Check Tab: ads
        $adsRes = $this->actingAs($this->user)
            ->getJson("/api/meta-ads?tab=ads&ad_account_id={$account->id}");

        $adsRes->assertStatus(200);
    }

    /**
     * 5. Test Entity Status Updates and Edits (Campaign, AdSet, Ad)
     */
    public function test_entity_updates_and_toggle_status(): void
    {
        $account = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_test_status',
            'account_name' => 'Status Account',
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $account->id,
            'name' => 'Initial Campaign',
            'status' => 'ACTIVE',
            'daily_budget' => 20.00,
        ]);

        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'name' => 'Initial AdSet',
            'status' => 'ACTIVE',
        ]);

        $ad = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSet->id,
            'name' => 'Initial Ad',
            'headline' => 'Initial Headline',
            'primary_text' => 'Initial Body',
            'status' => 'ACTIVE',
        ]);

        // Toggle Campaign Status to PAUSED
        $resCamp = $this->actingAs($this->user)
            ->putJson("/api/meta-ads/campaigns/{$campaign->id}", [
                'status' => 'PAUSED',
                'daily_budget' => 35.00,
            ]);

        $resCamp->assertStatus(200);
        $this->assertDatabaseHas('meta_campaigns', [
            'id' => $campaign->id,
            'status' => 'PAUSED',
            'daily_budget' => 35.00,
        ]);

        // Toggle AdSet Status
        $resAdSet = $this->actingAs($this->user)
            ->putJson("/api/meta-ads/ad-sets/{$adSet->id}", [
                'status' => 'PAUSED',
                'bid_amount' => 1.50,
            ]);

        $resAdSet->assertStatus(200);
        $this->assertDatabaseHas('meta_ad_sets', [
            'id' => $adSet->id,
            'status' => 'PAUSED',
            'bid_amount' => 1.50,
        ]);

        // Toggle Ad Status & Headline
        $resAd = $this->actingAs($this->user)
            ->putJson("/api/meta-ads/ads/{$ad->id}", [
                'status' => 'PAUSED',
                'headline' => 'Updated Super Headline',
            ]);

        $resAd->assertStatus(200);
        $this->assertDatabaseHas('meta_ads', [
            'id' => $ad->id,
            'status' => 'PAUSED',
            'headline' => 'Updated Super Headline',
        ]);
    }

    /**
     * 6. Test Campaign Deletion
     */
    public function test_campaign_deletion(): void
    {
        $account = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_test_del',
            'account_name' => 'Delete Test Account',
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $account->id,
            'name' => 'Campaign to Delete',
            'status' => 'ACTIVE',
        ]);

        $res = $this->actingAs($this->user)
            ->deleteJson("/api/meta-ads/campaigns/{$campaign->id}");

        $res->assertStatus(200)
            ->assertJson([
                'message' => 'Campaign deleted successfully.',
            ]);

        $this->assertDatabaseMissing('meta_campaigns', [
            'id' => $campaign->id,
        ]);
    }

    /**
     * 7. Test Targeting Autocomplete Search
     */
    public function test_targeting_autocomplete_search(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/search*' => Http::response([
                'data' => [
                    ['id' => '6003139272972', 'name' => 'Online shopping', 'type' => 'adinterest'],
                    ['id' => '6003268412851', 'name' => 'E-commerce', 'type' => 'adinterest'],
                ],
            ], 200),
        ]);

        $this->whatsappChannel->update([
            'credentials' => [
                'access_token' => 'EAAB_valid_targeting_token',
            ],
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/targeting-search?q=shopping');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'results' => [
                    '*' => ['id', 'name', 'type'],
                ],
            ]);

        $this->assertCount(2, $response->json('results'));
    }

    /**
     * 8. Test Timeseries Analytics Endpoint
     */
    public function test_analytics_endpoint(): void
    {
        $response = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/analytics?days=14');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'timeseries' => [
                    '*' => ['date', 'label', 'spend', 'conversations', 'clicks', 'impressions'],
                ],
                'platform_breakdown' => [
                    '*' => ['name', 'share', 'spend', 'conversations'],
                ],
                'summary' => ['spend', 'conversations', 'cpr'],
            ]);
    }

    /**
     * 9. Test Leads Retrieval
     */
    public function test_leads_retrieval(): void
    {
        MetaAdLead::create([
            'tenant_id' => $this->tenant->id,
            'meta_lead_id' => 'lead_test_987',
            'form_data' => [
                'full_name' => 'Alice Walker',
                'email' => 'alice@example.com',
                'phone_number' => '+15559876543',
            ],
            'status' => 'NEW',
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/leads');

        $response->assertStatus(200)
            ->assertJsonPath('data.0.meta_lead_id', 'lead_test_987');
    }

    /**
     * 10. Test Telemetry Sync Endpoint
     */
    public function test_sync_telemetry(): void
    {
        $response = $this->actingAs($this->user)
            ->postJson('/api/meta-ads/sync');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'records_synced',
            ]);
    }

    /**
     * 11. Test Click-to-WhatsApp Flow Automation Referral Trigger
     */
    public function test_click_to_whatsapp_ad_referral_triggers_flow_runner(): void
    {
        $account = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_ctwa_flow',
            'account_name' => 'CTWA Account',
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $account->id,
            'name' => 'CTWA Promo',
            'status' => 'ACTIVE',
        ]);

        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'name' => 'CTWA AdSet',
            'status' => 'ACTIVE',
        ]);

        $ad = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSet->id,
            'meta_ad_id' => 'meta_ad_ctwa_999',
            'name' => 'CTWA Inbound Ad',
            'headline' => 'Get 25% Off Storewide',
            'linked_flow_id' => $this->flow->id,
            'status' => 'ACTIVE',
        ]);

        // Contact & Conversation
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'CTWA',
            'last_name' => 'Lead',
            'phone' => '+15553334444',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $this->whatsappChannel->id,
            'external_chat_id' => '15553334444@s.whatsapp.net',
            'status' => 'open',
        ]);

        // Incoming message with Meta Ad Referral Metadata
        $message = Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'sender_type' => 'contact',
            'direction' => 'inbound',
            'type' => 'text',
            'body' => 'Hi! I saw your ad for 25% off.',
            'metadata' => [
                'referral' => [
                    'source_id' => 'meta_ad_ctwa_999',
                    'source_type' => 'ad',
                    'headline' => 'Get 25% Off Storewide',
                ],
            ],
        ]);

        $flowTriggerService = app(FlowTriggerService::class);
        $triggered = $flowTriggerService->handleInboundMessage($message, $conversation, $this->whatsappChannel, $contact);

        $this->assertTrue($triggered);

        // Verify Flow Execution record was created with CTWA context variables
        $execution = FlowExecution::where('tenant_id', $this->tenant->id)
            ->where('flow_version_id', $this->flowVersion->id)
            ->where('contact_id', $contact->id)
            ->first();

        $this->assertNotNull($execution);
        $this->assertEquals('meta_ad_ctwa_999', $execution->context['variables']['ad_id']);
        $this->assertEquals('Get 25% Off Storewide', $execution->context['variables']['ad_headline']);
    }

    /**
     * 12. Test Uploading Creative Media
     */
    public function test_upload_creative_media(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $file = \Illuminate\Http\UploadedFile::fake()->image('ad_banner.png', 800, 800);

        $response = $this->actingAs($this->user)
            ->postJson('/api/meta-ads/upload-media', [
                'file' => $file,
            ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'url',
                'relative_url',
                'file_name',
                'media_type',
                'mime_type',
            ]);

        $this->assertTrue($response->json('success'));
        $this->assertEquals('image', $response->json('media_type'));
    }

    /**
     * 13. Test Campaign creation payload strictly follows Meta Marketing API v21.0 specs
     */
    public function test_campaign_creation_and_meta_api_payload_compliance(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_99887766',
            'account_name' => 'Official Meta Specs Ad Account',
            'access_token' => 'EAAB_TEST_TOKEN_CAMPAIGN',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'name' => 'Scale Summer Sale CTWA',
            'objective' => 'OUTCOME_ENGAGEMENT',
            'buying_type' => 'AUCTION',
            'status' => 'ACTIVE',
            'budget_mode' => 'CBO',
            'daily_budget' => 75.50,
            'special_ad_categories' => [],
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/act_99887766/campaigns' => function ($request) {
                $data = $request->data();
                $this->assertEquals('Scale Summer Sale CTWA', $data['name']);
                $this->assertEquals('OUTCOME_ENGAGEMENT', $data['objective']);
                $this->assertEquals('ACTIVE', $data['status']);
                $this->assertEquals('AUCTION', $data['buying_type']);
                $this->assertEquals(['NONE'], $data['special_ad_categories']);
                $this->assertEquals(7550, $data['daily_budget']); // $75.50 * 100 cents
                $this->assertEquals('EAAB_TEST_TOKEN_CAMPAIGN', $data['access_token']);

                return Http::response(['id' => '120210001122334455'], 200);
            },
        ]);

        $metaService = app(\App\Services\Meta\MetaAdsService::class);
        $res = $metaService->createCampaignOnMeta($campaign);

        $this->assertTrue($res['success']);
        $this->assertEquals('120210001122334455', $res['meta_campaign_id']);
        $this->assertEquals('120210001122334455', $campaign->fresh()->meta_campaign_id);
    }

    /**
     * 14. Test Ad Set creation strictly follows Meta Marketing API v21.0 specs
     */
    public function test_adset_creation_and_meta_api_payload_compliance(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_99887766',
            'account_name' => 'Ad Set Official Specs Account',
            'access_token' => 'EAAB_TEST_TOKEN_ADSET',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'meta_campaign_id' => '120210001122334455',
            'name' => 'Parent Campaign',
            'status' => 'ACTIVE',
        ]);

        $startTime = Carbon::now()->addHour();
        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'name' => 'High Value Retargeting Set',
            'status' => 'ACTIVE',
            'optimization_goal' => 'CONVERSATIONS',
            'billing_event' => 'IMPRESSIONS',
            'daily_budget' => 30.00,
            'bid_amount' => 2.50,
            'start_time' => $startTime,
            'destination_type' => 'WHATSAPP',
            'whatsapp_phone_number' => '+15551234567',
            'targeting_spec' => [
                'geo_locations' => ['countries' => ['US', 'CA']],
                'age_min' => 25,
                'age_max' => 50,
            ],
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/act_99887766/adsets' => function ($request) use ($startTime) {
                $data = $request->data();
                $this->assertEquals('High Value Retargeting Set', $data['name']);
                $this->assertEquals('120210001122334455', $data['campaign_id']);
                $this->assertEquals('ACTIVE', $data['status']);
                $this->assertEquals('CONVERSATIONS', $data['optimization_goal']);
                $this->assertEquals('IMPRESSIONS', $data['billing_event']);
                $this->assertEquals(3000, $data['daily_budget']); // $30 * 100 cents
                $this->assertEquals(250, $data['bid_amount']); // $2.50 * 100 cents
                $this->assertEquals($startTime->toIso8601String(), $data['start_time']);
                $this->assertEquals('WHATSAPP', $data['destination_type']);

                $targeting = json_decode($data['targeting'], true);
                $this->assertEquals(['US', 'CA'], $targeting['geo_locations']['countries']);
                $this->assertEquals(25, $targeting['age_min']);

                $promotedObj = json_decode($data['promoted_object'], true);
                $this->assertEquals('+15551234567', $promotedObj['whatsapp_phone_number']);

                return Http::response(['id' => '120210009988776655'], 200);
            },
        ]);

        $metaService = app(\App\Services\Meta\MetaAdsService::class);
        $res = $metaService->createAdSetOnMeta($adSet);

        $this->assertTrue($res['success']);
        $this->assertEquals('120210009988776655', $res['meta_ad_set_id']);
        $this->assertEquals('120210009988776655', $adSet->fresh()->meta_ad_set_id);
    }

    /**
     * 15. Test Ad & Creative creation adheres to picture vs image_hash and link URL specs
     */
    public function test_ad_creation_and_creative_spec_compliance(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_99887766',
            'account_name' => 'Ad Creative Specs Account',
            'access_token' => 'EAAB_TEST_TOKEN_AD',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'meta_campaign_id' => '120210001122334455',
            'name' => 'Parent Campaign',
            'status' => 'ACTIVE',
        ]);

        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'meta_ad_set_id' => '120210009988776655',
            'name' => 'Parent Ad Set',
            'status' => 'ACTIVE',
            'whatsapp_phone_number' => '+15551234567',
        ]);

        $ad = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSet->id,
            'name' => 'Summer Clearance Creative #1',
            'status' => 'ACTIVE',
            'page_id' => 'page_123456789',
            'primary_text' => 'Get 50% discount when ordering via WhatsApp today!',
            'headline' => 'Exclusive WhatsApp Sale',
            'description' => 'Fast delivery guaranteed',
            'cta_type' => 'SEND_WHATSAPP_MESSAGE',
            'media_urls' => ['https://cdn.example.com/images/summer-sale.jpg'],
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/act_99887766/adcreatives' => function ($request) {
                $data = $request->data();
                $this->assertEquals('Creative: Summer Clearance Creative #1', $data['name']);
                $spec = json_decode($data['object_story_spec'], true);

                $this->assertEquals('page_123456789', $spec['page_id']);
                $linkData = $spec['link_data'];
                $this->assertEquals('Get 50% discount when ordering via WhatsApp today!', $linkData['message']);
                $this->assertEquals('Exclusive WhatsApp Sale', $linkData['name']);
                $this->assertEquals('Fast delivery guaranteed', $linkData['description']);
                // Strict check: picture URL must be set in picture, NOT image_hash!
                $this->assertEquals('https://cdn.example.com/images/summer-sale.jpg', $linkData['picture']);
                $this->assertArrayNotHasKey('image_hash', $linkData);
                $this->assertEquals('https://wa.me/15551234567', $linkData['link']);
                $this->assertEquals('SEND_WHATSAPP_MESSAGE', $linkData['call_to_action']['type']);

                return Http::response(['id' => 'cr_778899001122'], 200);
            },
            'https://graph.facebook.com/v21.0/act_99887766/ads' => function ($request) {
                $data = $request->data();
                $this->assertEquals('Summer Clearance Creative #1', $data['name']);
                $this->assertEquals('120210009988776655', $data['adset_id']);
                $this->assertEquals('ACTIVE', $data['status']);
                $creative = json_decode($data['creative'], true);
                $this->assertEquals('cr_778899001122', $creative['creative_id']);

                return Http::response(['id' => 'ad_11223344556677'], 200);
            },
        ]);

        $metaService = app(\App\Services\Meta\MetaAdsService::class);
        $res = $metaService->createAdOnMeta($ad);

        $this->assertTrue($res['success']);
        $this->assertEquals('ad_11223344556677', $res['meta_ad_id']);
        $this->assertEquals('ad_11223344556677', $ad->fresh()->meta_ad_id);
        $this->assertEquals('cr_778899001122', $ad->fresh()->meta_creative_id);
    }

    /**
     * 16. Test Campaign, Ad Set, and Ad updates propagate to Meta Graph API
     */
    public function test_campaign_and_adset_and_ad_updates_push_to_meta(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_55667788',
            'account_name' => 'Entity Update Test Account',
            'access_token' => 'EAAB_TEST_TOKEN_UPDATES',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'meta_campaign_id' => 'meta_camp_update_99',
            'name' => 'Initial Campaign Name',
            'status' => 'ACTIVE',
            'daily_budget' => 20.00,
        ]);

        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'meta_ad_set_id' => 'meta_adset_update_99',
            'name' => 'Initial Ad Set Name',
            'status' => 'ACTIVE',
            'daily_budget' => 15.00,
        ]);

        $ad = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSet->id,
            'meta_ad_id' => 'meta_ad_update_99',
            'meta_creative_id' => 'meta_cr_update_99',
            'name' => 'Initial Ad Name',
            'status' => 'ACTIVE',
            'headline' => 'Initial Headline',
            'primary_text' => 'Initial Primary Text',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/meta_camp_update_99' => function ($request) {
                $data = $request->data();
                $this->assertEquals('Brand New Campaign Name', $data['name']);
                $this->assertEquals('PAUSED', $data['status']);
                $this->assertEquals(4500, $data['daily_budget']); // $45.00 * 100
                return Http::response(['success' => true], 200);
            },
            'https://graph.facebook.com/v21.0/meta_adset_update_99' => function ($request) {
                $data = $request->data();
                $this->assertEquals('Brand New Ad Set Name', $data['name']);
                $this->assertEquals(2800, $data['daily_budget']); // $28.00 * 100
                return Http::response(['success' => true], 200);
            },
            'https://graph.facebook.com/v21.0/act_55667788/adcreatives' => Http::response(['id' => 'cr_new_updated_id'], 200),
            'https://graph.facebook.com/v21.0/meta_ad_update_99' => function ($request) {
                $data = $request->data();
                $this->assertEquals('Brand New Ad Name', $data['name']);
                $this->assertEquals('PAUSED', $data['status']);
                return Http::response(['success' => true], 200);
            },
        ]);

        // 1. Update Campaign via API
        $campRes = $this->actingAs($this->user)
            ->putJson("/api/meta-ads/campaigns/{$campaign->id}", [
                'name' => 'Brand New Campaign Name',
                'status' => 'PAUSED',
                'daily_budget' => 45.00,
            ]);
        $campRes->assertStatus(200);
        $this->assertEquals('Brand New Campaign Name', $campaign->fresh()->name);
        $this->assertEquals('PAUSED', $campaign->fresh()->status);
        $this->assertEquals(45.00, (float) $campaign->fresh()->daily_budget);

        // 2. Update Ad Set via API
        $adSetRes = $this->actingAs($this->user)
            ->putJson("/api/meta-ads/ad-sets/{$adSet->id}", [
                'name' => 'Brand New Ad Set Name',
                'daily_budget' => 28.00,
            ]);
        $adSetRes->assertStatus(200);
        $this->assertEquals('Brand New Ad Set Name', $adSet->fresh()->name);
        $this->assertEquals(28.00, (float) $adSet->fresh()->daily_budget);

        // 3. Update Ad via API
        $adRes = $this->actingAs($this->user)
            ->putJson("/api/meta-ads/ads/{$ad->id}", [
                'name' => 'Brand New Ad Name',
                'status' => 'PAUSED',
                'headline' => 'Updated Brand Headline',
            ]);
        $adRes->assertStatus(200);
        $this->assertEquals('Brand New Ad Name', $ad->fresh()->name);
        $this->assertEquals('PAUSED', $ad->fresh()->status);
    }

    /**
     * 17. Test Syncing pre-existing Campaigns, AdSets, Ads, and Insights directly from Meta
     */
    public function test_sync_campaigns_from_meta_imports_genuine_tree_without_mock_data(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_1010202030',
            'account_name' => 'Pre-existing Production Meta Account',
            'access_token' => 'EAAB_GENUINE_META_SYNC_TOKEN',
            'is_default' => true,
        ]);

        Http::fake([
            // 1. Campaigns from Meta
            'https://graph.facebook.com/v21.0/act_1010202030/campaigns*' => Http::response([
                'data' => [
                    [
                        'id' => '12022001112233',
                        'name' => 'Pre-existing Meta Campaign 1',
                        'objective' => 'OUTCOME_LEADS',
                        'status' => 'ACTIVE',
                        'buying_type' => 'AUCTION',
                        'daily_budget' => '10000', // $100.00
                        'special_ad_categories' => [],
                    ],
                ],
            ], 200),

            // 2. Ad Sets from Meta
            'https://graph.facebook.com/v21.0/act_1010202030/adsets*' => Http::response([
                'data' => [
                    [
                        'id' => '12022002223344',
                        'campaign_id' => '12022001112233',
                        'name' => 'Pre-existing Meta Ad Set 1',
                        'status' => 'ACTIVE',
                        'optimization_goal' => 'CONVERSATIONS',
                        'billing_event' => 'IMPRESSIONS',
                        'daily_budget' => '5000', // $50.00
                        'bid_amount' => '150',   // $1.50
                        'destination_type' => 'WHATSAPP',
                        'promoted_object' => [
                            'whatsapp_phone_number' => '+15559876543',
                        ],
                        'targeting' => [
                            'geo_locations' => ['countries' => ['US']],
                            'age_min' => 20,
                            'age_max' => 60,
                        ],
                    ],
                ],
            ], 200),

            // 3. Ads from Meta
            'https://graph.facebook.com/v21.0/act_1010202030/ads*' => Http::response([
                'data' => [
                    [
                        'id' => '12022003334455',
                        'adset_id' => '12022002223344',
                        'name' => 'Pre-existing Meta Ad 1',
                        'status' => 'ACTIVE',
                        'creative' => [
                            'id' => 'cr_meta_existing_1',
                            'object_story_spec' => [
                                'page_id' => 'page_existing_123',
                                'link_data' => [
                                    'message' => 'Real imported primary text from Meta',
                                    'name' => 'Real imported headline',
                                    'description' => 'Real imported description',
                                    'picture' => 'https://graph.facebook.com/images/real_photo.jpg',
                                    'call_to_action' => [
                                        'type' => 'SEND_WHATSAPP_MESSAGE',
                                    ],
                                ],
                            ],
                        ],
                        'preview_shareable_link' => 'https://fb.me/ad_preview_link_123',
                    ],
                ],
            ], 200),

            // 4. Insights Telemetry from Meta
            'https://graph.facebook.com/v21.0/act_1010202030/insights*' => Http::response([
                'data' => [
                    [
                        'ad_id' => '12022003334455',
                        'adset_id' => '12022002223344',
                        'campaign_id' => '12022001112233',
                        'date_start' => '2026-10-10',
                        'impressions' => 12500,
                        'reach' => 9800,
                        'spend' => 45.50,
                        'clicks' => 320,
                        'ctr' => 2.56,
                        'cpc' => 0.142,
                        'cpm' => 3.64,
                        'actions' => [
                            ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => 28],
                            ['action_type' => 'lead', 'value' => 14],
                        ],
                        'publisher_platform' => 'instagram',
                    ],
                ],
            ], 200),
        ]);

        // Call sync-campaigns endpoint
        $response = $this->actingAs($this->user)
            ->postJson("/api/meta-ads/accounts/{$adAccount->id}/sync-campaigns");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'success' => true,
                    'campaigns_synced' => 1,
                    'ad_sets_synced' => 1,
                    'ads_synced' => 1,
                    'insights_synced' => 1,
                ],
            ]);

        // Verify Campaign was genuinely imported
        $this->assertDatabaseHas('meta_campaigns', [
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => '12022001112233',
            'name' => 'Pre-existing Meta Campaign 1',
            'objective' => 'OUTCOME_LEADS',
            'status' => 'ACTIVE',
            'daily_budget' => 100.00, // Converted from 10000 cents
        ]);

        // Verify Ad Set was genuinely imported with relationship
        $importedCamp = MetaCampaign::where('meta_campaign_id', '12022001112233')->first();
        $this->assertDatabaseHas('meta_ad_sets', [
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $importedCamp->id,
            'meta_ad_set_id' => '12022002223344',
            'name' => 'Pre-existing Meta Ad Set 1',
            'status' => 'ACTIVE',
            'destination_type' => 'WHATSAPP',
            'whatsapp_phone_number' => '+15559876543',
            'daily_budget' => 50.00, // Converted from 5000 cents
            'bid_amount' => 1.50,   // Converted from 150 cents
        ]);

        // Verify Ad was genuinely imported with relationship & creative data
        $importedAdSet = MetaAdSet::where('meta_ad_set_id', '12022002223344')->first();
        $this->assertDatabaseHas('meta_ads', [
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $importedAdSet->id,
            'meta_ad_id' => '12022003334455',
            'name' => 'Pre-existing Meta Ad 1',
            'status' => 'ACTIVE',
            'headline' => 'Real imported headline',
            'primary_text' => 'Real imported primary text from Meta',
            'meta_preview_url' => 'https://fb.me/ad_preview_link_123',
        ]);

        // Verify telemetry insight record was created
        $insight = MetaAdInsight::where('tenant_id', $this->tenant->id)
            ->where('meta_ad_account_id', $adAccount->id)
            ->first();
        $this->assertNotNull($insight);
        $this->assertEquals('2026-10-10', $insight->date->toDateString());
        $this->assertEquals(12500, $insight->impressions);
        $this->assertEquals(45.50, (float) $insight->spend);
        $this->assertEquals(28, $insight->conversations_started);
        $this->assertEquals(14, $insight->leads_count);
    }

    /**
     * 18. Test Analytics Platform Breakdown has zero hardcoded multipliers
     */
    public function test_analytics_platform_breakdown_zero_mock_multipliers(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_breakdown_test',
            'account_name' => 'Analytics Breakdown Test',
            'is_default' => true,
        ]);

        // Test genuine zero breakdown when no insights telemetry exist
        $resEmpty = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/analytics?days=30');

        $resEmpty->assertStatus(200);
        $this->assertEmpty($resEmpty->json('platform_breakdown'));

        // Insert real insight with publisher_platform in raw_meta_data
        MetaAdInsight::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'date' => Carbon::now()->subDays(2)->toDateString(),
            'impressions' => 5000,
            'reach' => 4000,
            'spend' => 80.00,
            'clicks' => 120,
            'conversations_started' => 20,
            'raw_meta_data' => [
                'publisher_platform' => 'instagram',
            ],
        ]);

        $resFilled = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/analytics?days=30');

        $resFilled->assertStatus(200);
        $platforms = $resFilled->json('platform_breakdown');
        $this->assertCount(1, $platforms);
        $this->assertEquals('Instagram', $platforms[0]['name']);
        $this->assertEquals(80.00, $platforms[0]['spend']);
        $this->assertEquals(20, $platforms[0]['conversations']);
        $this->assertEquals(100.0, $platforms[0]['share']);
    }

    /**
     * 19. Test Meta Lead Sync from Graph API with Contact Upsert and Lead Record
     */
    public function test_meta_lead_sync_from_graph_api(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_lead_sync_test',
            'account_name' => 'Lead Sync Account',
            'access_token' => 'EAAB_test_token_lead_sync',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'meta_campaign_id' => '12022001111111',
            'name' => 'Lead Gen Campaign',
            'objective' => 'OUTCOME_LEADS',
            'status' => 'ACTIVE',
        ]);

        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'meta_ad_set_id' => '12022002222222',
            'name' => 'Lead Gen Ad Set',
            'status' => 'ACTIVE',
        ]);

        $ad = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSet->id,
            'meta_ad_id' => '9900112233',
            'name' => 'Lead Gen Ad Creative',
            'status' => 'ACTIVE',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/9900112233/leads*' => Http::response([
                'data' => [
                    [
                        'id' => 'leadgen_official_111',
                        'created_time' => '2026-10-14T08:00:00+0000',
                        'ad_id' => '9900112233',
                        'ad_name' => 'Lead Gen Ad Creative',
                        'field_data' => [
                            ['name' => 'full_name', 'values' => ['Sarah Connor']],
                            ['name' => 'email', 'values' => ['sarah@sky.net']],
                            ['name' => 'phone_number', 'values' => ['+14155552671']],
                        ],
                    ],
                ],
            ]),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson('/api/meta-ads/leads/sync', [
                'ad_account_id' => $adAccount->id,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'leads_synced' => 1,
            ]);

        // Verify MetaAdLead record in database
        $this->assertDatabaseHas('meta_ad_leads', [
            'tenant_id' => $this->tenant->id,
            'meta_ad_id' => $ad->id,
            'meta_lead_id' => 'leadgen_official_111',
            'status' => 'SYNCED_TO_CRM',
        ]);

        // Verify Contact created in CRM
        $this->assertDatabaseHas('contacts', [
            'tenant_id' => $this->tenant->id,
            'phone' => '+14155552671',
            'first_name' => 'Sarah',
            'last_name' => 'Connor',
            'email' => 'sarah@sky.net',
        ]);
    }

    /**
     * 20. Test Click-to-WhatsApp Inbound Referral Lead Capture and Telemetry Increment
     */
    public function test_click_to_whatsapp_lead_capture_and_telemetry_increment(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_ctwa_capture',
            'account_name' => 'CTWA Capture Account',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'meta_campaign_id' => '12022003333333',
            'name' => 'CTWA Inbound Promo',
            'objective' => 'MESSAGES',
            'status' => 'ACTIVE',
        ]);

        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'meta_ad_set_id' => '12022004444444',
            'name' => 'CTWA Inbound Ad Set',
            'status' => 'ACTIVE',
            'linked_flow_id' => $this->flow->id,
        ]);

        $ad = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSet->id,
            'meta_ad_id' => 'ctwa_ad_777',
            'name' => 'Special Promo Offer Ad',
            'status' => 'ACTIVE',
        ]);

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Elena',
            'last_name' => 'Rostova',
            'phone' => '+15559876543',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'channel_connection_id' => $this->whatsappChannel->id,
            'external_chat_id' => '+15559876543@s.whatsapp.net',
            'status' => 'open',
        ]);

        $referralData = [
            'source_id' => 'ctwa_ad_777',
            'source_type' => 'ad',
            'source_url' => 'https://fb.me/ad_777',
            'headline' => 'Special 50% Off Promo',
            'body' => 'Get the best deal today',
        ];

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'sender_identifier' => '+15559876543',
            'body' => 'Hi, I saw your ad about the special promo!',
            'metadata' => [
                'referral' => $referralData,
            ],
        ]);

        // Service executes Click-to-WhatsApp lead capture
        $metaAdsService = app(\App\Services\Meta\MetaAdsService::class);
        $lead = $metaAdsService->recordClickToWhatsAppLead(
            $message,
            $conversation,
            $contact,
            $referralData
        );

        $this->assertNotNull($lead);
        $this->assertEquals($ad->id, $lead->meta_ad_id);
        $this->assertEquals($contact->id, $lead->contact_id);
        $this->assertEquals('NEW', $lead->status);
        $this->assertEquals('Special Promo Offer Ad', $lead->ad->name);
        $this->assertEquals('CTWA Inbound Promo', $lead->ad->adSet->campaign->name);

        // Verify that today's telemetry insight was incremented
        $todayInsight = MetaAdInsight::where('tenant_id', $this->tenant->id)
            ->where('meta_ad_account_id', $adAccount->id)
            ->whereDate('date', Carbon::today())
            ->first();

        $this->assertNotNull($todayInsight);
        $this->assertEquals(1, $todayInsight->conversations_started);
    }

    /**
     * 21. Test Leadgen Webhook Processing and Automatic Flow Trigger
     */
    public function test_leadgen_webhook_processing_and_flow_execution(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_webhook_lead',
            'account_name' => 'Webhook Account',
            'access_token' => 'EAAB_test_webhook_token',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'meta_campaign_id' => '12022005555555',
            'name' => 'Auto Qualifier Campaign',
            'objective' => 'OUTCOME_LEADS',
            'status' => 'ACTIVE',
        ]);

        $adSet = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaign->id,
            'meta_ad_set_id' => '12022006666666',
            'name' => 'Qualifier Ad Set',
            'status' => 'ACTIVE',
        ]);

        $ad = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSet->id,
            'meta_ad_id' => 'ad_leadgen_555',
            'name' => 'Qualifier Ad',
            'status' => 'ACTIVE',
            'linked_flow_id' => $this->flow->id,
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/leadgen_wh_999*' => Http::response([
                'id' => 'leadgen_wh_999',
                'created_time' => '2026-10-14T09:00:00+0000',
                'ad_id' => 'ad_leadgen_555',
                'field_data' => [
                    ['name' => 'full_name', 'values' => ['John Matrix']],
                    ['name' => 'phone_number', 'values' => ['+12025550199']],
                    ['name' => 'email', 'values' => ['matrix@commando.com']],
                ],
            ]),
        ]);

        $metaAdsService = app(\App\Services\Meta\MetaAdsService::class);
        $lead = $metaAdsService->processLeadgenWebhook([
            'leadgen_id' => 'leadgen_wh_999',
            'ad_id' => 'ad_leadgen_555',
            'page_id' => '1020304050',
            'created_time' => 1760432400,
        ]);

        $this->assertNotNull($lead);
        $this->assertEquals('leadgen_wh_999', $lead->meta_lead_id);
        $this->assertEquals($ad->id, $lead->meta_ad_id);

        // Verify contact created
        $contact = Contact::where('tenant_id', $this->tenant->id)
            ->where('phone', '+12025550199')
            ->first();
        $this->assertNotNull($contact);
        $this->assertEquals('John', $contact->first_name);
        $this->assertEquals('Matrix', $contact->last_name);
        $this->assertEquals('matrix@commando.com', $contact->email);

        // Verify Flow Execution triggered
        $execution = FlowExecution::where('flow_version_id', $this->flowVersion->id)
            ->where('contact_id', $contact->id)
            ->first();
        $this->assertNotNull($execution);
    }

    /**
     * 22. Test Leads Filtering, Search, and First-Class Attribute Exposure
     */
    public function test_leads_filtering_search_and_account_scoping(): void
    {
        $accountA = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_filter_a',
            'account_name' => 'Account A',
        ]);
        $accountB = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_filter_b',
            'account_name' => 'Account B',
        ]);

        $campaignA = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $accountA->id,
            'name' => 'Alpha Campaign',
            'status' => 'ACTIVE',
        ]);
        $campaignB = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $accountB->id,
            'name' => 'Beta Campaign',
            'status' => 'ACTIVE',
        ]);

        $adSetA = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaignA->id,
            'name' => 'Alpha Ad Set',
            'status' => 'ACTIVE',
        ]);
        $adSetB = MetaAdSet::create([
            'tenant_id' => $this->tenant->id,
            'meta_campaign_id' => $campaignB->id,
            'name' => 'Beta Ad Set',
            'status' => 'ACTIVE',
        ]);

        $adA = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSetA->id,
            'meta_ad_id' => 'ad_alpha_1',
            'name' => 'Alpha Ad',
            'status' => 'ACTIVE',
        ]);
        $adB = MetaAd::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_set_id' => $adSetB->id,
            'meta_ad_id' => 'ad_beta_2',
            'name' => 'Beta Ad',
            'status' => 'ACTIVE',
        ]);

        MetaAdLead::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_id' => $adA->id,
            'meta_lead_id' => 'lead_alpha',
            'form_data' => [
                'full_name' => 'Alice Wonderland',
                'phone_number' => '+14150001111',
                'email' => 'alice@wonder.land',
            ],
            'status' => 'NEW',
        ]);

        MetaAdLead::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_id' => $adB->id,
            'meta_lead_id' => 'lead_beta',
            'form_data' => [
                'full_name' => 'Bob Builder',
                'phone_number' => '+14150002222',
                'email' => 'bob@builder.org',
            ],
            'status' => 'NEW',
        ]);

        // 1. Search by name
        $searchRes = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/leads?search=Alice');
        $searchRes->assertStatus(200);
        $this->assertCount(1, $searchRes->json('data'));
        $this->assertEquals('Alice Wonderland', $searchRes->json('data.0.full_name'));
        $this->assertEquals('+14150001111', $searchRes->json('data.0.phone_number'));
        $this->assertEquals('Alpha Campaign', $searchRes->json('data.0.campaign_name'));
        $this->assertEquals('ad_alpha_1', $searchRes->json('data.0.meta_ad_id'));

        // 2. Filter by Account B
        $accountRes = $this->actingAs($this->user)
            ->getJson('/api/meta-ads/leads?ad_account_id=' . $accountB->id);
        $accountRes->assertStatus(200);
        $this->assertCount(1, $accountRes->json('data'));
        $this->assertEquals('Bob Builder', $accountRes->json('data.0.full_name'));
        $this->assertEquals('Beta Campaign', $accountRes->json('data.0.campaign_name'));
    }

    /**
     * 23. Test Sync Insights with Pagination (paging.next) and Real Action Mapping
     */
    public function test_sync_insights_pagination_and_action_attribution(): void
    {
        $adAccount = MetaAdAccount::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => 'act_paging_test',
            'account_name' => 'Paging Account',
            'access_token' => 'EAAB_test_paging_token',
            'is_default' => true,
        ]);

        $campaign = MetaCampaign::create([
            'tenant_id' => $this->tenant->id,
            'meta_ad_account_id' => $adAccount->id,
            'meta_campaign_id' => '12022007777777',
            'name' => 'Paging Campaign',
            'objective' => 'MESSAGES',
            'status' => 'ACTIVE',
        ]);

        $nextPageUrl = 'https://graph.facebook.com/v21.0/act_paging_test/insights?after=cursor_next_page_123';

        $insightsCallCount = 0;
        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$insightsCallCount, $nextPageUrl) {
            $queryString = $request->toPsrRequest()->getUri()->getQuery();
            $fullUrl = $request->url() . ($queryString ? "?{$queryString}" : '');

            if (str_contains($fullUrl, 'breakdowns=publisher_platform')) {
                return Http::response([
                    'data' => [
                        [
                            'publisher_platform' => 'facebook',
                            'spend' => '50.00',
                            'impressions' => '9000',
                            'reach' => '8000',
                            'clicks' => '140',
                            'actions' => [
                                ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '20'],
                            ],
                        ],
                        [
                            'publisher_platform' => 'instagram',
                            'spend' => '25.00',
                            'impressions' => '5000',
                            'reach' => '4000',
                            'clicks' => '80',
                            'actions' => [
                                ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '10'],
                            ],
                        ],
                    ],
                ]);
            }

            if (str_contains($fullUrl, 'act_paging_test/insights')) {
                $insightsCallCount++;
                if ($insightsCallCount === 1) {
                    return Http::response([
                        'data' => [
                            [
                                'ad_id' => '12022008888888',
                                'date_start' => '2026-10-12',
                                'date_stop' => '2026-10-12',
                                'campaign_id' => '12022007777777',
                                'impressions' => '6000',
                                'reach' => '5000',
                                'spend' => '30.00',
                                'clicks' => '90',
                                'cpc' => '0.33',
                                'cpm' => '5.00',
                                'ctr' => '1.50',
                                'actions' => [
                                    ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '12'],
                                    ['action_type' => 'lead', 'value' => '4'],
                                ],
                            ],
                        ],
                        'paging' => [
                            'next' => $nextPageUrl,
                        ],
                    ]);
                }

                // Page 2 (terminal page without paging.next)
                return Http::response([
                    'data' => [
                        [
                            'ad_id' => '12022008888888',
                            'date_start' => '2026-10-13',
                            'date_stop' => '2026-10-13',
                            'campaign_id' => '12022007777777',
                            'impressions' => '8000',
                            'reach' => '7000',
                            'spend' => '45.00',
                            'clicks' => '130',
                            'cpc' => '0.34',
                            'cpm' => '5.62',
                            'ctr' => '1.62',
                            'actions' => [
                                ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '18'],
                                ['action_type' => 'lead', 'value' => '7'],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response(['data' => []]);
        });

        $metaAdsService = app(\App\Services\Meta\MetaAdsService::class);
        $syncedCount = $metaAdsService->syncInsightsForAccount($adAccount);

        $this->assertEquals(2, $syncedCount['synced']);

        // Verify both pages recorded insights
        $insights = MetaAdInsight::where('tenant_id', $this->tenant->id)
            ->where('meta_ad_account_id', $adAccount->id)
            ->orderBy('date')
            ->get();

        $this->assertCount(2, $insights);
        $this->assertEquals('2026-10-12', $insights[0]->date->toDateString());
        $this->assertEquals(30.00, (float) $insights[0]->spend);
        $this->assertEquals(12, $insights[0]->conversations_started);
        $this->assertEquals(4, $insights[0]->leads_count);

        $this->assertEquals('2026-10-13', $insights[1]->date->toDateString());
        $this->assertEquals(45.00, (float) $insights[1]->spend);
        $this->assertEquals(18, $insights[1]->conversations_started);
        $this->assertEquals(7, $insights[1]->leads_count);

        // Verify publisher platform breakdown saved into account metadata
        $freshAccount = $adAccount->fresh();
        $breakdown = $freshAccount->metadata['platform_breakdown'] ?? [];
        $this->assertCount(2, $breakdown);
        $this->assertEquals('facebook', $breakdown[0]['key']);
        $this->assertEquals(50.00, $breakdown[0]['spend']);
        $this->assertEquals('instagram', $breakdown[1]['key']);
        $this->assertEquals(25.00, $breakdown[1]['spend']);
    }
}
