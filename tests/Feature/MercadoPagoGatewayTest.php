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
use App\Services\Payments\Drivers\MercadoPagoGatewayDriver;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MercadoPagoGatewayTest extends TestCase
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
            'company_name' => 'Mercado Demo Corp',
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Carlos',
            'last_name' => 'Silva',
            'email' => 'carlos.silva@example.com',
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
            ['code' => 'BRL'],
            [
                'name' => 'Brazilian Real',
                'symbol' => 'R$',
                'payment_gateway' => 'mercadopago',
                'is_active' => true,
                'is_default' => true,
            ]
        );

        $this->plan = Plan::create([
            'name' => 'Pro Latin America',
            'slug' => 'pro-latin-america',
            'is_active' => true,
        ]);

        $this->planPrice = PlanPrice::create([
            'plan_id' => $this->plan->id,
            'currency_id' => $this->currency->id,
            'amount' => 9900,
            'billing_interval' => 'month',
            'mercadopago_plan_id' => '2c9380848mockplan12345',
            'stripe_price_id' => 'price_test_brl_month',
        ]);

        PlatformSetting::updateOrCreate(
            ['key' => 'payment_gateways_config'],
            [
                'value' => [
                    'active_gateway' => 'mercadopago',
                    'gateways' => [
                        'mercadopago' => [
                            'enabled' => true,
                            'mode' => 'test',
                            'public_key' => 'TEST-public-key-12345',
                            'access_token' => 'TEST-access-token-67890',
                            'webhook_secret' => 'mock-webhook-secret-xyz',
                        ]
                    ]
                ]
            ]
        );
    }

    public function test_mercadopago_driver_resolves_and_implements_interface()
    {
        $manager = app(PaymentGatewayManager::class);
        $driver = $manager->driver('mercadopago');

        $this->assertInstanceOf(PaymentGatewayInterface::class, $driver);
        $this->assertInstanceOf(MercadoPagoGatewayDriver::class, $driver);
        $this->assertEquals('mercadopago', $driver->getSlug());
        $this->assertEquals('Mercado Pago', $driver->getName());
        $this->assertEquals('TEST-public-key-12345', $driver->getPublishableKey());
    }

    public function test_admin_can_save_and_retrieve_mercadopago_configuration()
    {
        $payload = [
            'active_gateway' => 'mercadopago',
            'gateways' => [
                'mercadopago' => [
                    'enabled' => true,
                    'mode' => 'test',
                    'public_key' => 'TEST-pubkey-abc123456789',
                    'access_token' => 'TEST-token-def987654321',
                    'webhook_secret' => 'whsec-mp-secret-999',
                ]
            ]
        ];

        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/payment-gateways', $payload);
        $response->assertStatus(200);

        $manager = app(PaymentGatewayManager::class);
        $summary = $manager->getAllGatewaysSummary();

        $this->assertEquals('mercadopago', $summary['active_gateway']);
        $this->assertArrayHasKey('mercadopago', $summary['gateways']);
        $this->assertTrue($summary['gateways']['mercadopago']['enabled']);
        $this->assertTrue($summary['gateways']['mercadopago']['has_secret']);
        $this->assertTrue($summary['gateways']['mercadopago']['has_webhook_secret']);
        $this->assertEquals('/payments/mercadopago.png', $summary['gateways']['mercadopago']['logo']);
    }

    public function test_admin_can_test_mercadopago_connection_with_mock()
    {
        Http::fake([
            'https://api.mercadopago.com/users/me' => Http::response([
                'id' => 123456789,
                'nickname' => 'TEST_USER_MP',
                'site_id' => 'MLB',
            ], 200),
        ]);

        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/payment-gateways/test', [
            'gateway' => 'mercadopago',
            'credentials' => [
                'public_key' => 'TEST-public-key-12345',
                'access_token' => 'TEST-access-token-67890',
                'mode' => 'test',
            ]
        ]);

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertStringContainsString('TEST_USER_MP', $response->json('message'));
    }

    public function test_mercadopago_create_price_creates_recurring_preapproval_plan()
    {
        Http::fake([
            'https://api.mercadopago.com/preapproval_plan' => Http::response([
                'id' => '2c9380848_new_preapproval_plan_id',
                'status' => 'active',
                'reason' => 'WhatsOmni Plan',
            ], 201),
        ]);

        $driver = app(PaymentGatewayManager::class)->driver('mercadopago');
        $planId = $driver->createPrice('prod_whatsomni_pro', 9900, 'BRL', 'month', 'WhatsOmni Pro Monthly');

        $this->assertEquals('2c9380848_new_preapproval_plan_id', $planId);
    }

    public function test_mercadopago_checkout_creates_preapproval_subscription_session()
    {
        Http::fake([
            'https://api.mercadopago.com/preapproval' => Http::response([
                'id' => '2c9380848mock_sub_session_999',
                'status' => 'pending',
                'init_point' => 'https://www.mercadopago.com.br/subscriptions/checkout?preapproval_id=2c9380848mock_sub_session_999',
                'sandbox_init_point' => 'https://sandbox.mercadopago.com.br/subscriptions/checkout?preapproval_id=2c9380848mock_sub_session_999',
            ], 201),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/billing/checkout', [
            'plan_id' => $this->plan->id,
            'price_id' => $this->planPrice->id,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'immediate' => false,
            'gateway' => 'mercadopago',
            'subscription_id' => '2c9380848mock_sub_session_999',
        ]);
        $this->assertStringContainsString('preapproval_id=2c9380848mock_sub_session_999', $response->json('checkout_url'));
    }

    public function test_mercadopago_webhook_handles_subscription_preapproval_authorized()
    {
        $preapprovalId = '2c9380848_authorized_sub_001';

        Http::fake([
            "https://api.mercadopago.com/preapproval/{$preapprovalId}" => Http::response([
                'id' => $preapprovalId,
                'status' => 'authorized',
                'external_reference' => (string) $this->tenant->id,
                'preapproval_plan_id' => $this->planPrice->mercadopago_plan_id,
                'payer_id' => 987654321,
                'payer_email' => $this->user->email,
                'next_payment_date' => now()->addMonth()->toIso8601String(),
            ], 200),
        ]);

        $payload = [
            'type' => 'subscription_preapproval',
            'action' => 'updated',
            'data' => [
                'id' => $preapprovalId,
            ]
        ];

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/mercadopago',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $response->assertStatus(200);

        $this->tenant->refresh();
        $this->assertEquals('active', $this->tenant->status);
        $this->assertEquals($preapprovalId, $this->tenant->mercadopago_subscription_id);
        $this->assertEquals('987654321', $this->tenant->mercadopago_customer_id);
        $this->assertEquals($this->plan->id, $this->tenant->plan_id);
    }

    public function test_mercadopago_webhook_handles_subscription_cancelled()
    {
        $this->tenant->update([
            'mercadopago_subscription_id' => '2c9380848_sub_to_cancel_888',
            'status' => 'active',
        ]);

        Http::fake([
            'https://api.mercadopago.com/preapproval/2c9380848_sub_to_cancel_888' => Http::response([
                'id' => '2c9380848_sub_to_cancel_888',
                'status' => 'cancelled',
                'external_reference' => (string) $this->tenant->id,
            ], 200),
        ]);

        $payload = [
            'type' => 'subscription_preapproval',
            'action' => 'updated',
            'data' => [
                'id' => '2c9380848_sub_to_cancel_888',
            ]
        ];

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/mercadopago',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $response->assertStatus(200);

        $this->tenant->refresh();
        $this->assertEquals('suspended', $this->tenant->status);
        $this->assertNull($this->tenant->mercadopago_subscription_id);
    }

    public function test_mercadopago_webhook_handles_payment_approved()
    {
        $paymentId = '1234567890_pay';
        $preapprovalId = '2c9380848_recurring_sub_pay';

        $this->tenant->update([
            'mercadopago_subscription_id' => $preapprovalId,
            'status' => 'active',
            'plan_id' => $this->plan->id,
        ]);

        Http::fake([
            "https://api.mercadopago.com/v1/payments/{$paymentId}" => Http::response([
                'id' => 1234567890,
                'status' => 'approved',
                'external_reference' => (string) $this->tenant->id,
                'transaction_amount' => 99.00,
                'currency_id' => 'BRL',
                'description' => 'WhatsOmni Pro Monthly',
                'date_approved' => now()->toIso8601String(),
                'point_of_interaction' => [
                    'transaction_data' => [
                        'subscription_id' => $preapprovalId,
                    ]
                ]
            ], 200),
        ]);

        $payload = [
            'type' => 'payment',
            'action' => 'payment.created',
            'data' => [
                'id' => $paymentId,
            ]
        ];

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/mercadopago',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $response->assertStatus(200);

        $this->tenant->refresh();
        $this->assertEquals('active', $this->tenant->status);
        $this->assertEquals($this->plan->id, $this->tenant->plan_id);
    }

    public function test_mercadopago_driver_rejects_unsupported_subscription_currency()
    {
        $driver = app(PaymentGatewayManager::class)->driver('mercadopago');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Currency 'INR' is not supported for Mercado Pago recurring subscriptions.");

        $driver->createPrice('prod_mock_123', 5000, 'INR', 'month');
    }

    public function test_admin_cannot_assign_mercadopago_to_unsupported_currency()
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
            'payment_gateway' => 'mercadopago',
        ]);

        $response->assertStatus(422);
        $response->assertJsonFragment([
            'message' => "Currency 'INR' is not supported by Mercado Pago Subscriptions. Supported currencies: " . implode(', ', MercadoPagoGatewayDriver::SUPPORTED_SUBSCRIPTION_CURRENCIES) . ".",
        ]);
    }
}
