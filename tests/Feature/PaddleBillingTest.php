<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\Drivers\PaddleGatewayDriver;
use App\Contracts\PaymentGatewayInterface;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaddleBillingTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $adminRole;
    protected User $tenantUser;
    protected Tenant $tenant;
    protected Currency $usdCurrency;
    protected Plan $paidPlan;
    protected PlanPrice $paddlePrice;

    protected function setUp(): void
    {
        parent::setUp();

        // Superadmin Admin Model and Role
        $this->adminRole = AdminRole::create([
            'name' => 'Super Admin',
            'permissions' => ['*'],
        ]);

        $this->admin = Admin::create([
            'role_id' => $this->adminRole->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'superadmin@whatsomni.io',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        // Create currency linked to paddle
        $this->usdCurrency = Currency::updateOrCreate(
            ['code' => 'USD'],
            [
                'name' => 'US Dollar',
                'symbol' => '$',
                'payment_gateway' => 'paddle',
                'is_active' => true,
                'is_default' => true,
            ]
        );

        // Tenant and Tenant User
        $this->tenant = Tenant::create([
            'company_name' => 'Paddle SaaS Company',
            'status' => 'trial',
            'currency_id' => $this->usdCurrency->id,
        ]);

        $this->tenantUser = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Paddle',
            'last_name' => 'Customer',
            'email' => 'customer@paddledemo.com',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        // Create a Plan with Paddle product and price IDs
        $this->paidPlan = Plan::create([
            'name' => 'Paddle Pro Plan',
            'paddle_product_id' => 'pro_mock_paddle_123',
            'max_team_members' => 10,
            'max_campaigns' => 10,
            'max_integrations' => 5,
            'own_crm_access' => true,
            'max_channels' => 10,
            'max_automations' => 10,
            'is_active' => true,
        ]);

        $this->paddlePrice = PlanPrice::create([
            'plan_id' => $this->paidPlan->id,
            'currency_id' => $this->usdCurrency->id,
            'amount' => 4900,
            'paddle_price_id' => 'pri_mock_paddle_4900',
            'billing_interval' => 'month',
        ]);
    }

    /**
     * Test Paddle driver resolves and implements PaymentGatewayInterface.
     */
    public function test_paddle_driver_resolves_and_implements_interface(): void
    {
        $manager = app(PaymentGatewayManager::class);
        $driver = $manager->driver('paddle');

        $this->assertInstanceOf(PaymentGatewayInterface::class, $driver);
        $this->assertInstanceOf(PaddleGatewayDriver::class, $driver);
        $this->assertEquals('paddle', $driver->getSlug());
        $this->assertEquals('Paddle', $driver->getName());
    }

    /**
     * Test superadmin can configure Paddle credentials in payment gateways settings.
     */
    public function test_superadmin_can_save_paddle_gateway_config(): void
    {
        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/payment-gateways', [
            'gateways' => [
                'paddle' => [
                    'enabled' => true,
                    'mode' => 'sandbox',
                    'client_token' => 'test_789xyz123clienttoken',
                    'api_key' => 'paddlev2_sec_mock_key_999',
                    'webhook_secret' => 'pdl_ntfset_secret_hash_123',
                ]
            ]
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        // Verify stored in platform settings and summary
        $manager = app(PaymentGatewayManager::class);
        $this->assertEquals('test_789xyz123clienttoken', $manager->getRawConfig('paddle', 'client_token'));
        $this->assertEquals('sandbox', $manager->getRawConfig('paddle', 'mode'));
        $this->assertEquals('pdl_ntfset_secret_hash_123', $manager->getRawConfig('paddle', 'webhook_secret'));

        $summary = $manager->getAllGatewaysSummary();
        $this->assertArrayHasKey('paddle', $summary['gateways']);
        $this->assertTrue($summary['gateways']['paddle']['enabled']);
        $this->assertTrue($summary['gateways']['paddle']['has_secret']);
        $this->assertTrue($summary['gateways']['paddle']['has_webhook_secret']);
        $this->assertEquals('/payments/paddle.png', $summary['gateways']['paddle']['logo']);
    }

    /**
     * Test superadmin test connection endpoint with mock Paddle API.
     */
    public function test_superadmin_can_test_paddle_connection(): void
    {
        Http::fake([
            'https://sandbox-api.paddle.com/products*' => Http::response([
                'data' => [
                    ['id' => 'pro_01h...']
                ]
            ], 200),
        ]);

        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/payment-gateways/test', [
            'gateway' => 'paddle',
            'credentials' => [
                'mode' => 'sandbox',
                'api_key' => 'paddlev2_sec_mock_key_999',
                'client_token' => 'test_client_token',
            ]
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);
        $this->assertStringContainsString('Paddle connection verified successfully', $response->json('message'));
    }

    /**
     * Test tenant checkout generates Paddle checkout transaction and returns URL.
     */
    public function test_tenant_checkout_generates_paddle_session(): void
    {
        $this->actingAs($this->tenantUser);

        // Configure paddle in platform settings
        app(PaymentGatewayManager::class)->saveConfig([
            'active_gateway' => 'paddle',
            'paddle' => [
                'enabled' => true,
                'mode' => 'sandbox',
                'client_token' => 'test_token',
                'api_key' => 'paddlev2_key',
            ]
        ]);

        Http::fake([
            'https://sandbox-api.paddle.com/customers*' => Http::response([
                'data' => [
                    'id' => 'ctm_mock_paddle_123',
                ]
            ], 200),
            'https://sandbox-api.paddle.com/transactions*' => Http::response([
                'data' => [
                    'id' => 'txn_mock_paddle_777',
                    'status' => 'ready',
                    'checkout' => [
                        'url' => 'https://sandbox-checkout.paddle.com/?_ptxn=txn_mock_paddle_777'
                    ]
                ]
            ], 200),
        ]);

        $response = $this->postJson('/api/billing/checkout', [
            'plan_id' => $this->paidPlan->id,
            'price_id' => $this->paddlePrice->id,
            'interval' => 'month',
        ]);

        $response->assertOk()
            ->assertJsonPath('gateway', 'paddle')
            ->assertJsonPath('checkout_url', 'https://sandbox-checkout.paddle.com/?_ptxn=txn_mock_paddle_777')
            ->assertJsonPath('transaction_id', 'txn_mock_paddle_777');
    }

    /**
     * Test tenant checkout auto-provisions Paddle price when paddle_price_id is initially empty.
     */
    public function test_tenant_checkout_auto_provisions_paddle_price_when_empty(): void
    {
        $this->actingAs($this->tenantUser);

        app(PaymentGatewayManager::class)->saveConfig([
            'active_gateway' => 'paddle',
            'paddle' => [
                'enabled' => true,
                'mode' => 'sandbox',
                'client_token' => 'test_token',
                'api_key' => 'paddlev2_key',
            ]
        ]);

        $unprovisionedPrice = PlanPrice::create([
            'plan_id' => $this->paidPlan->id,
            'currency_id' => $this->usdCurrency->id,
            'amount' => 49000,
            'paddle_price_id' => null,
            'billing_interval' => 'year',
        ]);

        Http::fake([
            'https://sandbox-api.paddle.com/customers*' => Http::response([
                'data' => [
                    'id' => 'ctm_mock_paddle_123',
                ]
            ], 200),
            'https://sandbox-api.paddle.com/transactions*' => Http::response([
                'data' => [
                    'id' => 'txn_mock_paddle_888',
                    'status' => 'ready',
                    'checkout' => [
                        'url' => 'https://sandbox-checkout.paddle.com/?_ptxn=txn_mock_paddle_888'
                    ]
                ]
            ], 200),
        ]);

        $response = $this->postJson('/api/billing/checkout', [
            'plan_id' => $this->paidPlan->id,
            'interval' => 'yearly',
        ]);

        $response->assertOk()
            ->assertJsonPath('gateway', 'paddle')
            ->assertJsonPath('transaction_id', 'txn_mock_paddle_888');

        $this->assertNotNull($unprovisionedPrice->fresh()->paddle_price_id);
        $this->assertStringStartsWith('pri_', $unprovisionedPrice->fresh()->paddle_price_id);
    }

    /**
     * Test verifying Paddle transaction on client-side redirect.
     */
    public function test_tenant_can_verify_paddle_transaction(): void
    {
        $this->actingAs($this->tenantUser);

        app(PaymentGatewayManager::class)->saveConfig([
            'paddle' => [
                'enabled' => true,
                'mode' => 'sandbox',
                'api_key' => 'paddlev2_key',
            ]
        ]);

        Http::fake([
            'https://sandbox-api.paddle.com/transactions/txn_mock_paddle_777' => Http::response([
                'data' => [
                    'id' => 'txn_mock_paddle_777',
                    'status' => 'completed',
                    'customer_id' => 'ctm_paddle_customer_123',
                    'subscription_id' => 'sub_paddle_subscription_456',
                    'custom_data' => [
                        'tenant_id' => $this->tenant->id,
                        'plan_id' => $this->paidPlan->id,
                    ],
                    'items' => [
                        [
                            'price' => [
                                'id' => 'pri_mock_paddle_4900'
                            ]
                        ]
                    ]
                ]
            ], 200),
        ]);

        $response = $this->postJson('/api/billing/paddle/verify', [
            'transaction_id' => 'txn_mock_paddle_777',
            'plan_id' => $this->paidPlan->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->tenant->refresh();
        $this->assertEquals('active', $this->tenant->status);
        $this->assertEquals('sub_paddle_subscription_456', $this->tenant->paddle_subscription_id);
        $this->assertEquals('ctm_paddle_customer_123', $this->tenant->paddle_customer_id);
        $this->assertEquals($this->paidPlan->id, $this->tenant->plan_id);
    }

    /**
     * Test inbound Paddle webhook handler with valid HMAC-SHA256 signature.
     */
    public function test_paddle_webhook_activates_subscription_with_valid_signature(): void
    {
        $secret = 'pdl_ntfset_secret_hash_123';
        app(PaymentGatewayManager::class)->saveConfig([
            'paddle' => [
                'enabled' => true,
                'webhook_secret' => $secret,
            ]
        ]);

        $payload = [
            'event_id' => 'evt_mock_123',
            'event_type' => 'subscription.activated',
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'id' => 'sub_paddle_active_888',
                'customer_id' => 'ctm_paddle_999',
                'status' => 'active',
                'custom_data' => [
                    'tenant_id' => $this->tenant->id,
                    'plan_id' => $this->paidPlan->id,
                ],
                'items' => [
                    [
                        'price' => [
                            'id' => 'pri_mock_paddle_4900'
                        ]
                    ]
                ]
            ]
        ];

        $rawBody = json_encode($payload);
        $ts = (string) time();
        $hmac = hash_hmac('sha256', "{$ts}:{$rawBody}", $secret);
        $signatureHeader = "ts={$ts};h1={$hmac}";

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/paddle',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PADDLE_SIGNATURE' => $signatureHeader,
            ],
            $rawBody
        );

        $response->assertOk()
            ->assertJson(['status' => 'success']);

        $this->tenant->refresh();
        $this->assertEquals('active', $this->tenant->status);
        $this->assertEquals('sub_paddle_active_888', $this->tenant->paddle_subscription_id);
        $this->assertEquals('ctm_paddle_999', $this->tenant->paddle_customer_id);
        $this->assertEquals($this->paidPlan->id, $this->tenant->plan_id);
    }

    /**
     * Test inbound Paddle webhook rejects forged signature with 401.
     */
    public function test_paddle_webhook_rejects_invalid_signature(): void
    {
        app(PaymentGatewayManager::class)->saveConfig([
            'paddle' => [
                'enabled' => true,
                'webhook_secret' => 'correct_secret',
            ]
        ]);

        $rawBody = json_encode(['event_type' => 'subscription.activated']);
        $signatureHeader = "ts=" . time() . ";h1=invalid_forged_hash";

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/paddle',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PADDLE_SIGNATURE' => $signatureHeader,
            ],
            $rawBody
        );

        $response->assertStatus(401)
            ->assertJson(['message' => 'Invalid Paddle webhook signature.']);
    }

    /**
     * Test Paddle webhook suspends tenant on subscription.canceled.
     */
    public function test_paddle_webhook_suspends_tenant_on_cancel(): void
    {
        $secret = 'pdl_ntfset_secret_hash_123';
        app(PaymentGatewayManager::class)->saveConfig([
            'paddle' => [
                'enabled' => true,
                'webhook_secret' => $secret,
            ]
        ]);

        // Prepare tenant with active paddle subscription
        $this->tenant->update([
            'status' => 'active',
            'paddle_subscription_id' => 'sub_paddle_to_cancel',
            'plan_id' => $this->paidPlan->id,
        ]);

        $payload = [
            'event_id' => 'evt_mock_cancel_123',
            'event_type' => 'subscription.canceled',
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'id' => 'sub_paddle_to_cancel',
                'status' => 'canceled',
                'custom_data' => [
                    'tenant_id' => $this->tenant->id,
                ]
            ]
        ];

        $rawBody = json_encode($payload);
        $ts = (string) time();
        $hmac = hash_hmac('sha256', "{$ts}:{$rawBody}", $secret);
        $signatureHeader = "ts={$ts};h1={$hmac}";

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/paddle',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PADDLE_SIGNATURE' => $signatureHeader,
            ],
            $rawBody
        );

        $response->assertOk()
            ->assertJson(['status' => 'success']);

        $this->tenant->refresh();
        $this->assertEquals('suspended', $this->tenant->status);
    }
}
