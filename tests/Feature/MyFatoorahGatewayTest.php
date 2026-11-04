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
use App\Services\Payments\Drivers\MyFatoorahGatewayDriver;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MyFatoorahGatewayTest extends TestCase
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
            'company_name' => 'Gulf Omni Tech LLC',
            'status' => 'active',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Tariq',
            'last_name' => 'Al-Mansoor',
            'email' => 'tariq@gulfomni.com',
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
            ['code' => 'AED'],
            [
                'name' => 'UAE Dirham',
                'symbol' => 'AED',
                'payment_gateway' => 'myfatoorah',
                'is_active' => true,
                'is_default' => true,
            ]
        );

        $this->plan = Plan::create([
            'name' => 'Pro Middle East Enterprise',
            'slug' => 'pro-middle-east-enterprise',
            'is_active' => true,
        ]);

        $this->planPrice = PlanPrice::create([
            'plan_id' => $this->plan->id,
            'currency_id' => $this->currency->id,
            'amount' => 19900, // 199.00 AED
            'billing_interval' => 'month',
            'myfatoorah_plan_id' => 'mf_plan_enterprise_aed_monthly',
            'stripe_price_id' => 'price_test_aed_month',
        ]);

        PlatformSetting::updateOrCreate(
            ['key' => 'payment_gateways_config'],
            [
                'value' => [
                    'active_gateway' => 'myfatoorah',
                    'gateways' => [
                        'myfatoorah' => [
                            'enabled' => true,
                            'mode' => 'test',
                            'api_key' => 'rLdQ2Tx1mock_myfatoorah_token_xyz',
                            'public_key' => 'PK-myfatoorah-test-12345',
                            'webhook_secret' => 'whsec-mf-secret-test-999',
                        ]
                    ]
                ]
            ]
        );
    }

    public function test_myfatoorah_driver_resolves_and_implements_interface()
    {
        $manager = app(PaymentGatewayManager::class);
        $driver = $manager->driver('myfatoorah');

        $this->assertInstanceOf(PaymentGatewayInterface::class, $driver);
        $this->assertInstanceOf(MyFatoorahGatewayDriver::class, $driver);
        $this->assertEquals('myfatoorah', $driver->getSlug());
        $this->assertEquals('MyFatoorah', $driver->getName());
        $this->assertEquals('PK-myfatoorah-test-12345', $driver->getPublishableKey());
    }

    public function test_admin_can_save_and_retrieve_myfatoorah_configuration()
    {
        $payload = [
            'active_gateway' => 'myfatoorah',
            'gateways' => [
                'myfatoorah' => [
                    'enabled' => true,
                    'mode' => 'test',
                    'api_key' => 'rLdQ2Tx1mock_updated_token_9999',
                    'public_key' => 'PK-myfatoorah-updated-54321',
                    'webhook_secret' => 'whsec-mf-updated-secret-888',
                ]
            ]
        ];

        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/payment-gateways', $payload);
        $response->assertStatus(200);

        $manager = app(PaymentGatewayManager::class);
        $summary = $manager->getAllGatewaysSummary();

        $this->assertEquals('myfatoorah', $summary['active_gateway']);
        $this->assertArrayHasKey('myfatoorah', $summary['gateways']);
        $this->assertTrue($summary['gateways']['myfatoorah']['enabled']);
        $this->assertTrue($summary['gateways']['myfatoorah']['has_secret']);
        $this->assertTrue($summary['gateways']['myfatoorah']['has_webhook_secret']);
        $this->assertEquals('/payments/myfatoorah.png', $summary['gateways']['myfatoorah']['logo']);
    }

    public function test_admin_can_test_myfatoorah_connection_with_mock()
    {
        Http::fake([
            'https://apitest.myfatoorah.com/v2/InitiatePayment' => Http::response([
                'IsSuccess' => true,
                'Message' => 'Initiated Successfully',
                'ValidationErrors' => null,
                'Data' => [
                    'PaymentMethods' => [
                        ['PaymentMethodId' => 1, 'PaymentMethodEn' => 'KNET'],
                        ['PaymentMethodId' => 2, 'PaymentMethodEn' => 'VISA/MASTER'],
                        ['PaymentMethodId' => 6, 'PaymentMethodEn' => 'Mada'],
                    ]
                ]
            ], 200),
        ]);

        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/payment-gateways/test', [
            'gateway' => 'myfatoorah',
            'credentials' => [
                'api_key' => 'rLdQ2Tx1mock_myfatoorah_token_xyz',
                'mode' => 'test',
            ]
        ]);

        $response->assertStatus(200);
        $this->assertTrue($response->json('success'));
        $this->assertStringContainsString('verified successfully', $response->json('message'));
    }

    public function test_myfatoorah_create_price_generates_identifier()
    {
        $driver = app(PaymentGatewayManager::class)->driver('myfatoorah');
        $planId = $driver->createPrice('prod_whatsomni_gulf', 19900, 'AED', 'month', 'WhatsOmni Gulf Monthly');

        $this->assertStringStartsWith('mf_plan_', $planId);
        $this->assertStringContainsString('AED', $planId);
    }

    public function test_myfatoorah_checkout_creates_recurring_invoice_session()
    {
        $mockPaymentUrl = 'https://portaltest.myfatoorah.com/En/KWT/PayInvoice/Checkout?invoiceKey=1002345678';

        Http::fake([
            'https://apitest.myfatoorah.com/v2/ExecutePayment' => Http::response([
                'IsSuccess' => true,
                'Message' => 'Invoice Created Successfully',
                'ValidationErrors' => null,
                'Data' => [
                    'InvoiceId' => 1002345678,
                    'IsDirectPayment' => false,
                    'PaymentURL' => $mockPaymentUrl,
                    'CustomerReference' => "tenant_{$this->tenant->id}_price_{$this->planPrice->id}",
                    'UserDefinedField' => json_encode([
                        'tenant_id' => $this->tenant->id,
                        'plan_id' => $this->plan->id,
                        'plan_price_id' => $this->planPrice->id,
                    ]),
                    'RecurringModel' => [
                        'RecurringType' => 'Monthly',
                        'IntervalDays' => 30,
                        'Iteration' => 0,
                    ]
                ]
            ], 200),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/billing/checkout', [
            'plan_id' => $this->plan->id,
            'price_id' => $this->planPrice->id,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'immediate' => false,
            'gateway' => 'myfatoorah',
            'subscription_id' => 'mf_inv_1002345678',
        ]);
        $this->assertEquals($mockPaymentUrl, $response->json('checkout_url'));
    }

    public function test_myfatoorah_webhook_handles_payment_status_changed_and_activates_subscription()
    {
        $invoiceId = '1002345678';
        $recurringId = 'mf_rec_sub_998877';

        Http::fake([
            'https://apitest.myfatoorah.com/v2/GetPaymentStatus' => Http::response([
                'IsSuccess' => true,
                'Message' => 'Payment inquiry successful',
                'Data' => [
                    'InvoiceId' => $invoiceId,
                    'InvoiceStatus' => 'Paid',
                    'InvoiceValue' => 199.00,
                    'CustomerId' => 987654321,
                    'CustomerReference' => "tenant_{$this->tenant->id}_price_{$this->planPrice->id}",
                    'CustomerEmail' => $this->user->email,
                    'RecurringId' => $recurringId,
                    'UserDefinedField' => json_encode([
                        'tenant_id' => $this->tenant->id,
                        'plan_id' => $this->plan->id,
                        'plan_price_id' => $this->planPrice->id,
                    ]),
                    'InvoiceTransactions' => [
                        [
                            'TransactionId' => 'trx_1002345678_01',
                            'PaymentGateway' => 'KNET',
                            'TransactionStatus' => 'Succss',
                            'PaidCurrency' => 'AED',
                            'PaidCurrencyValue' => 199.00,
                        ]
                    ]
                ]
            ], 200),
        ]);

        $payload = [
            'Event' => 'PaymentStatusChanged',
            'Data' => [
                'InvoiceId' => $invoiceId,
                'RecurringId' => $recurringId,
                'CustomerReference' => "tenant_{$this->tenant->id}_price_{$this->planPrice->id}",
            ]
        ];

        $rawBody = json_encode($payload);
        $signature = base64_encode(hash_hmac('sha256', $rawBody, 'whsec-mf-secret-test-999', true));

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/myfatoorah',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_MYFATOORAH_SIGNATURE' => $signature,
            ],
            $rawBody
        );

        $response->assertStatus(200);

        $this->tenant->refresh();
        $this->assertEquals('active', $this->tenant->status);
        $this->assertEquals($recurringId, $this->tenant->myfatoorah_subscription_id);
        $this->assertEquals('987654321', $this->tenant->myfatoorah_customer_id);
        $this->assertEquals($this->plan->id, $this->tenant->plan_id);
    }

    public function test_myfatoorah_webhook_handles_recurring_status_cancelled()
    {
        $this->tenant->update([
            'plan_id' => $this->plan->id,
            'status' => 'active',
            'myfatoorah_subscription_id' => 'mf_rec_sub_to_cancel',
        ]);

        $payload = [
            'Event' => 'RecurringStatusChanged',
            'Data' => [
                'RecurringId' => 'mf_rec_sub_to_cancel',
                'RecurringStatus' => 'Cancelled',
                'CustomerReference' => "tenant_{$this->tenant->id}",
            ]
        ];

        $rawBody = json_encode($payload);
        $signature = base64_encode(hash_hmac('sha256', $rawBody, 'whsec-mf-secret-test-999', true));

        $response = $this->call(
            'POST',
            '/api/webhooks/billing/myfatoorah',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_MYFATOORAH_SIGNATURE' => $signature,
            ],
            $rawBody
        );

        $response->assertStatus(200);

        $this->tenant->refresh();
        $this->assertEquals('suspended', $this->tenant->status);
    }

    public function test_myfatoorah_rejects_unsupported_currency()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Currency 'BRL' is not supported for MyFatoorah recurring subscriptions.");

        $driver = app(PaymentGatewayManager::class)->driver('myfatoorah');
        $driver->createPrice('prod_whatsomni_test', 5000, 'BRL', 'month', 'Invalid Currency Test');
    }

    public function test_myfatoorah_currency_can_be_assigned_in_currency_controller()
    {
        $response = $this->actingAs($this->admin, 'admin')->postJson('/api/admin/currencies', [
            'code' => 'KWD',
            'name' => 'Kuwaiti Dinar',
            'symbol' => 'KD',
            'exchange_rate' => 0.31,
            'payment_gateway' => 'myfatoorah',
            'is_active' => true,
            'is_default' => false,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('currencies', [
            'code' => 'KWD',
            'payment_gateway' => 'myfatoorah',
        ]);
    }
}
