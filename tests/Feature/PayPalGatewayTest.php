<?php

namespace Tests\Feature;

use App\Contracts\PaymentGatewayInterface;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\Drivers\PayPalGatewayDriver;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PayPalGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $role;
    protected Tenant $tenant;
    protected User $user;
    protected Currency $currency;
    protected Plan $plan;
    protected PlanPrice $planPrice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'company_name' => 'Acme Global',
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@example.com',
            'password' => bcrypt('password123'),
        ]);

        $this->role = AdminRole::create([
            'name' => 'Super Admin',
            'permissions' => ['*'],
        ]);

        $this->admin = Admin::create([
            'role_id' => $this->role->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'superadmin@whatsomni.io',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $this->currency = Currency::updateOrCreate(
            ['code' => 'USD'],
            [
                'name' => 'US Dollar',
                'symbol' => '$',
                'payment_gateway' => 'paypal',
                'is_active' => true,
                'is_default' => true,
            ]
        );

        $this->plan = Plan::create([
            'name' => 'Enterprise Pro',
            'slug' => 'enterprise-pro',
            'is_active' => true,
        ]);

        $this->planPrice = PlanPrice::create([
            'plan_id' => $this->plan->id,
            'currency_id' => $this->currency->id,
            'amount' => 4900,
            'billing_interval' => 'month',
            'paypal_plan_id' => 'P-TESTPLAN12345',
            'stripe_price_id' => 'price_test_usd_month',
        ]);

        PlatformSetting::updateOrCreate(
            ['key' => 'payment_gateways_config'],
            [
                'value' => [
                    'active_gateway' => 'paypal',
                    'gateways' => [
                        'paypal' => [
                            'enabled' => true,
                            'mode' => 'test',
                            'client_id' => 'sb-test-client-id',
                            'client_secret' => 'sb-test-secret',
                        ]
                    ]
                ]
            ]
        );
    }

    public function test_paypal_driver_resolves_and_implements_interface()
    {
        $manager = app(PaymentGatewayManager::class);
        $driver = $manager->driver('paypal');

        $this->assertInstanceOf(PaymentGatewayInterface::class, $driver);
        $this->assertInstanceOf(PayPalGatewayDriver::class, $driver);
        $this->assertEquals('paypal', $driver->getSlug());
        $this->assertEquals('PayPal', $driver->getName());
    }

    public function test_admin_can_save_and_retrieve_paypal_gateway_configuration()
    {
        $payload = [
            'active_gateway' => 'paypal',
            'gateways' => [
                'paypal' => [
                    'enabled' => true,
                    'mode' => 'test',
                    'client_id' => 'sb-client-id-mock-1234567890',
                    'client_secret' => 'sb-secret-key-mock-0987654321',
                    'webhook_id' => 'wh-id-mock-999999',
                ]
            ]
        ];

        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/payment-gateways', $payload);
        $response->assertStatus(200);

        $manager = app(PaymentGatewayManager::class);
        $summary = $manager->getAllGatewaysSummary();

        $this->assertEquals('paypal', $summary['active_gateway']);
        $this->assertArrayHasKey('paypal', $summary['gateways']);
        $this->assertTrue($summary['gateways']['paypal']['enabled']);
        $this->assertTrue($summary['gateways']['paypal']['has_secret']);
        $this->assertTrue($summary['gateways']['paypal']['has_webhook_secret']);
        $this->assertEquals('/payments/paypal.svg', $summary['gateways']['paypal']['logo']);
    }

    public function test_admin_can_test_paypal_connection_with_mock()
    {
        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response([
                'access_token' => 'mock_paypal_access_token_123',
                'token_type' => 'Bearer',
                'expires_in' => 32400,
            ], 200),
        ]);

        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/payment-gateways/test', [
            'gateway' => 'paypal',
            'credentials' => [
                'client_id' => 'sb-test-client',
                'client_secret' => 'sb-test-secret',
                'mode' => 'test',
            ]
        ]);

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
    }

    public function test_paypal_checkout_creates_subscription_session()
    {
        PlatformSetting::updateOrCreate(
            ['key' => 'payment_gateways_config'],
            [
                'value' => [
                    'active_gateway' => 'paypal',
                    'gateways' => [
                        'paypal' => [
                            'enabled' => true,
                            'mode' => 'test',
                            'client_id' => 'sb-test-client-id',
                            'client_secret' => 'sb-test-secret',
                        ]
                    ]
                ]
            ]
        );

        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response([
                'access_token' => 'mock_token_abc',
                'expires_in' => 3600,
            ], 200),
            'https://api-m.sandbox.paypal.com/v1/billing/plans/*' => Http::response([
                'id' => 'P-TESTPLAN12345',
                'status' => 'ACTIVE',
            ], 200),
            'https://api-m.sandbox.paypal.com/v1/billing/subscriptions' => Http::response([
                'id' => 'I-SUB-PAYPAL-777',
                'status' => 'APPROVAL_PENDING',
                'links' => [
                    [
                        'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=BA-TEST-TOKEN-999',
                        'rel' => 'approve',
                        'method' => 'GET',
                    ]
                ]
            ], 201),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/billing/checkout', [
            'plan_id' => $this->plan->id,
            'price_id' => $this->planPrice->id,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'immediate' => false,
            'gateway' => 'paypal',
            'checkout_url' => 'https://www.sandbox.paypal.com/checkoutnow?token=BA-TEST-TOKEN-999',
        ]);
    }

    public function test_paypal_webhook_handles_subscription_activated()
    {
        $subId = 'I-SUB-PAYPAL-ACTIVATED-001';
        $payload = [
            'event_type' => 'BILLING.SUBSCRIPTION.ACTIVATED',
            'resource' => [
                'id' => $subId,
                'custom_id' => (string) $this->tenant->id,
                'plan_id' => $this->planPrice->paypal_plan_id,
                'subscriber' => [
                    'payer_id' => 'PAYER-ID-TEST-123',
                    'email_address' => $this->user->email,
                ],
            ]
        ];

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/paypal',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $response->assertStatus(200);

        $this->tenant->refresh();
        $this->assertEquals('active', $this->tenant->status);
        $this->assertEquals($subId, $this->tenant->paypal_subscription_id);
        $this->assertEquals('PAYER-ID-TEST-123', $this->tenant->paypal_customer_id);
        $this->assertEquals($this->plan->id, $this->tenant->plan_id);
    }

    public function test_paypal_webhook_handles_subscription_cancelled()
    {
        $this->tenant->update([
            'paypal_subscription_id' => 'I-SUB-TO-CANCEL-888',
            'status' => 'active',
        ]);

        $payload = [
            'event_type' => 'BILLING.SUBSCRIPTION.CANCELLED',
            'resource' => [
                'id' => 'I-SUB-TO-CANCEL-888',
            ]
        ];

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/paypal',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $response->assertStatus(200);

        $this->tenant->refresh();
        $this->assertEquals('suspended', $this->tenant->status);
        $this->assertNull($this->tenant->paypal_subscription_id);
    }

    public function test_user_can_verify_paypal_recurring_subscription()
    {
        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response([
                'access_token' => 'mock_token_verify',
                'expires_in' => 3600,
            ], 200),
            'https://api-m.sandbox.paypal.com/v1/billing/subscriptions/I-SUB-VERIFY-999' => Http::response([
                'id' => 'I-SUB-VERIFY-999',
                'status' => 'ACTIVE',
                'plan_id' => $this->planPrice->paypal_plan_id,
                'subscriber' => [
                    'payer_id' => 'PAYER-VERIFIED-99',
                    'email_address' => $this->user->email,
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/billing/paypal/verify', [
            'subscription_id' => 'I-SUB-VERIFY-999',
            'plan_id' => $this->plan->id,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);

        $this->tenant->refresh();
        $this->assertEquals('active', $this->tenant->status);
        $this->assertEquals('I-SUB-VERIFY-999', $this->tenant->paypal_subscription_id);
        $this->assertEquals('PAYER-VERIFIED-99', $this->tenant->paypal_customer_id);
    }

    public function test_paypal_driver_rejects_unsupported_subscription_currency()
    {
        $driver = app(PaymentGatewayManager::class)->driver('paypal');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Currency 'INR' is not supported for PayPal recurring subscriptions.");

        $driver->createPrice('PROD-MOCK-123', 5000, 'INR', 'month');
    }

    public function test_admin_cannot_assign_paypal_to_unsupported_currency()
    {
        $inrCurrency = Currency::firstOrCreate(
            ['code' => 'INR'],
            [
                'name' => 'Indian Rupee',
                'symbol' => '₹',
                'payment_gateway' => 'razorpay',
                'is_active' => true,
                'is_default' => false,
            ]
        );

        $response = $this->actingAs($this->admin, 'admin')->putJson("/api/admin/currencies/{$inrCurrency->id}", [
            'payment_gateway' => 'paypal',
        ]);

        $response->assertStatus(422);
        $response->assertJsonFragment([
            'message' => "Currency 'INR' is not supported by PayPal Subscriptions. Supported currencies: " . implode(', ', PayPalGatewayDriver::SUPPORTED_SUBSCRIPTION_CURRENCIES) . ". For INR, please select Razorpay or Stripe.",
        ]);
    }
}
