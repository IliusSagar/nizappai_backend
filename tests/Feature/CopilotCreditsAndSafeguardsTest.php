<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AIProviderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class CopilotCreditsAndSafeguardsTest extends TestCase
{
    use RefreshDatabase;

    protected AIProviderService $aiService;
    protected Tenant $tenant;
    protected User $user;
    protected Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clearResolvedInstances();

        $this->aiService = app(AIProviderService::class);

        $this->plan = Plan::create([
            'name' => 'Pro Business Plan',
            'description' => 'Test Plan',
            'trial_days' => 0,
            'max_team_members' => 5,
            'max_campaigns' => 10,
            'max_integrations' => 5,
            'own_crm_access' => true,
            'max_channels' => 5,
            'max_automations' => 10,
            'flow_credits' => 50,
            'monthly_ai_tokens' => 50000,
            'copilot_credits' => 20,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Global Workspace',
            'plan_id' => $this->plan->id,
            'used_copilot_credits' => 0,
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'owner@acmeglobal.com',
            'password' => bcrypt('Secret123!'),
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    /**
     * Test 1: Plan and Tenant Copilot Credits helpers.
     */
    public function test_tenant_copilot_credits_helpers(): void
    {
        $this->assertEquals(20, $this->tenant->getCopilotCreditsLimit());
        $this->assertEquals(0, $this->tenant->getUsedCopilotCredits());
        $this->assertEquals(20, $this->tenant->getRemainingCopilotCredits());
        $this->assertTrue($this->tenant->hasCopilotCredits());

        $this->tenant->update(['used_copilot_credits' => 15]);
        $this->assertEquals(5, $this->tenant->fresh()->getRemainingCopilotCredits());
        $this->assertTrue($this->tenant->fresh()->hasCopilotCredits());

        $this->tenant->update(['used_copilot_credits' => 20]);
        $this->assertEquals(0, $this->tenant->fresh()->getRemainingCopilotCredits());
        $this->assertFalse($this->tenant->fresh()->hasCopilotCredits());

        // Test unlimited plan (-1)
        $this->plan->update(['copilot_credits' => -1]);
        $this->assertEquals(-1, $this->tenant->fresh()->getCopilotCreditsLimit());
        $this->assertEquals(-1, $this->tenant->fresh()->getRemainingCopilotCredits());
        $this->assertTrue($this->tenant->fresh()->hasCopilotCredits());
    }

    /**
     * Test 2: Master Fixed mode enforces copilot credits.
     */
    public function test_master_fixed_mode_enforces_copilot_credits(): void
    {
        $this->aiService->setAiOperationalModel('master_fixed');

        // Initial state: has 20 credits -> allowed
        $check = $this->aiService->checkSafeguards($this->tenant->id, null, 'copilot');
        $this->assertNull($check);

        // Exhaust credits
        $this->tenant->update(['used_copilot_credits' => 20]);

        $checkBlocked = $this->aiService->checkSafeguards($this->tenant->id, null, 'copilot');
        $this->assertNotNull($checkBlocked);
        $this->assertTrue($checkBlocked['blocked']);
        $this->assertEquals('copilot_credits_exhausted', $checkBlocked['reason']);
    }

    /**
     * Test 3: Copilot does NOT consume or deduct Monthly AI Tokens.
     */
    public function test_copilot_does_not_consume_monthly_ai_tokens(): void
    {
        $this->aiService->setAiOperationalModel('master_fixed');

        // Tenant has 50,000 monthly_ai_tokens limit
        // Tenant uses 60,000 COPILOT tokens
        AiUsageLog::create([
            'tenant_id' => $this->tenant->id,
            'feature' => 'copilot',
            'provider' => 'groq',
            'model' => 'qwen',
            'prompt_tokens' => 40000,
            'completion_tokens' => 20000,
            'total_tokens' => 60000,
            'latency_ms' => 300,
            'status' => 'success',
        ]);

        // Copilot check itself is still allowed (as long as copilot credits remain)
        $copilotCheck = $this->aiService->checkSafeguards($this->tenant->id, null, 'copilot');
        $this->assertNull($copilotCheck);

        // Non-copilot feature (ai_chatbot) should NOT be blocked by copilot tokens!
        $chatbotCheck = $this->aiService->checkSafeguards($this->tenant->id, null, 'ai_chatbot');
        $this->assertNull($chatbotCheck);

        // Now log 50,000 tokens for ai_chatbot -> should now block chatbot
        AiUsageLog::create([
            'tenant_id' => $this->tenant->id,
            'feature' => 'ai_chatbot',
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
            'prompt_tokens' => 30000,
            'completion_tokens' => 20000,
            'total_tokens' => 50000,
            'latency_ms' => 400,
            'status' => 'success',
        ]);

        $chatbotCheckBlocked = $this->aiService->checkSafeguards($this->tenant->id, null, 'ai_chatbot');
        $this->assertNotNull($chatbotCheckBlocked);
        $this->assertEquals('monthly_tenant_quota_exceeded', $chatbotCheckBlocked['reason']);

        // Even though chatbot monthly tokens are exceeded, Copilot has its own credits and is NOT blocked!
        $copilotCheckStillAllowed = $this->aiService->checkSafeguards($this->tenant->id, null, 'copilot');
        $this->assertNull($copilotCheckStillAllowed);
    }

    /**
     * Test 4: BYOK mode completely exempts Monthly AI Tokens and Copilot Credits caps.
     */
    public function test_byok_mode_exempts_token_and_credits_caps(): void
    {
        $this->aiService->setAiOperationalModel('byok');

        // Exhaust copilot credits and exceed monthly tokens
        $this->tenant->update(['used_copilot_credits' => 999]);
        AiUsageLog::create([
            'tenant_id' => $this->tenant->id,
            'feature' => 'ai_chatbot',
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
            'prompt_tokens' => 500000,
            'completion_tokens' => 500000,
            'total_tokens' => 1000000,
            'latency_ms' => 400,
            'status' => 'success',
        ]);

        // In BYOK mode, copilot is NOT blocked by credits
        $copilotCheck = $this->aiService->checkSafeguards($this->tenant->id, null, 'copilot');
        $this->assertNull($copilotCheck);

        // In BYOK mode, chatbot is NOT blocked by monthly tokens
        $chatbotCheck = $this->aiService->checkSafeguards($this->tenant->id, null, 'ai_chatbot');
        $this->assertNull($chatbotCheck);
    }

    /**
     * Test 5: Dedicated Copilot Safeguards (Rate limiter per minute).
     */
    public function test_copilot_rate_limiter_safeguard(): void
    {
        $this->aiService->setAiOperationalModel('master_fixed');
        $this->aiService->setAiSafeguardsConfig([
            'copilot_rate_limit_per_minute' => 3,
        ]);

        // 3 allowed hits
        for ($i = 0; $i < 3; $i++) {
            $check = $this->aiService->checkSafeguards($this->tenant->id, null, 'copilot');
            $this->assertNull($check);
        }

        // 4th hit exceeds rate limit
        $blocked = $this->aiService->checkSafeguards($this->tenant->id, null, 'copilot');
        $this->assertNotNull($blocked);
        $this->assertEquals('copilot_rate_limit_exceeded', $blocked['reason']);
    }

    /**
     * Test 6: GET /api/copilot/credits endpoint returns correct payload.
     */
    public function test_get_copilot_credits_endpoint(): void
    {
        $this->aiService->setAiOperationalModel('master_fixed');
        $this->tenant->update(['used_copilot_credits' => 4]);

        $response = $this->actingAs($this->user)->getJson('/api/copilot/credits');
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'credits' => [
                'remaining' => 16,
                'max' => 20,
                'used' => 4,
                'is_unlimited' => false,
                'mode' => 'master_fixed',
            ],
        ]);

        // In BYOK mode
        $this->aiService->setAiOperationalModel('byok');
        $byokResponse = $this->actingAs($this->user)->getJson('/api/copilot/credits');
        $byokResponse->assertStatus(200);
        $byokResponse->assertJson([
            'success' => true,
            'credits' => [
                'remaining' => -1,
                'max' => -1,
                'is_unlimited' => true,
                'mode' => 'byok',
            ],
        ]);
    }
}
