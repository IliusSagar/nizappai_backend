<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\PlatformSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected Admin $admin;
    protected AdminRole $role;

    protected function setUp(): void
    {
        parent::setUp();

        $this->role = AdminRole::create([
            'name' => 'Super Admin',
            'permissions' => ['*'],
        ]);

        $this->admin = Admin::create([
            'role_id' => $this->role->id,
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'email' => 'admin_test@whatsomni.com',
            'password' => Hash::make('Secret123!'),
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
                        'publishable_key' => 'pk_test_123',
                        'secret_key' => 'sk_test_123',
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
                    'paypal' => [
                        'enabled' => true,
                        'mode' => 'test',
                        'client_id' => 'sb-test-123',
                        'client_secret' => 'secret-test-123',
                    ],
                    'paddle' => [
                        'enabled' => true,
                        'mode' => 'sandbox',
                        'api_key' => 'paddle_api_key_123',
                        'client_token' => 'test_token_123',
                    ],
                    'flutterwave' => [
                        'enabled' => true,
                        'mode' => 'test',
                        'public_key' => 'FLWPUBK_TEST-123',
                        'secret_key' => 'FLWSECK_TEST-123',
                    ],
                ]
            ]]
        );
    }

    public function test_superadmin_can_list_currencies(): void
    {
        $response = $this->actingAs($this->admin, 'admin')
            ->getJson('/api/admin/currencies');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'currencies' => [
                '*' => ['id', 'code', 'symbol', 'name', 'payment_gateway', 'is_active', 'is_default', 'pricing_count', 'tenant_count']
            ],
            'supported_gateways' => [
                '*' => ['slug', 'name', 'logo', 'is_configured', 'enabled']
            ]
        ]);
    }

    public function test_superadmin_can_create_currency(): void
    {
        Currency::where('code', 'SGD')->forceDelete();

        $response = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/currencies', [
                'code' => 'SGD',
                'symbol' => 'S$',
                'name' => 'Singapore Dollar',
                'payment_gateway' => 'stripe',
                'is_active' => true,
                'is_default' => false,
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('currencies', [
            'code' => 'SGD',
            'symbol' => 'S$',
            'name' => 'Singapore Dollar',
            'payment_gateway' => 'stripe',
            'is_active' => true,
            'is_default' => false,
        ]);
    }

    public function test_creating_currency_with_unconfigured_gateway_fails(): void
    {
        Currency::where('code', 'NZD')->forceDelete();

        // Unconfigure paddle
        PlatformSetting::updateOrCreate(
            ['key' => 'payment_gateways_config'],
            ['value' => [
                'active_gateway' => 'stripe',
                'gateways' => [
                    'paddle' => [
                        'enabled' => false,
                        'api_key' => '',
                    ],
                ]
            ]]
        );

        $response = $this->actingAs($this->admin, 'admin')
            ->postJson('/api/admin/currencies', [
                'code' => 'NZD',
                'symbol' => 'NZ$',
                'name' => 'New Zealand Dollar',
                'payment_gateway' => 'paddle',
                'is_active' => true,
                'is_default' => false,
            ]);

        $response->assertStatus(422);
        $response->assertJsonFragment([
            'message' => "The payment gateway 'paddle' is not configured. Please configure its API credentials in Settings > Payment Gateways first."
        ]);
    }

    public function test_superadmin_can_update_currency_and_set_new_primary(): void
    {
        $usd = Currency::firstOrCreate(
            ['code' => 'USD'],
            ['symbol' => '$', 'name' => 'US Dollar', 'payment_gateway' => 'stripe', 'is_active' => true, 'is_default' => true]
        );
        $usd->update(['is_default' => true, 'is_active' => true]);

        $inr = Currency::firstOrCreate(
            ['code' => 'INR'],
            ['symbol' => '₹', 'name' => 'Indian Rupee', 'payment_gateway' => 'razorpay', 'is_active' => true, 'is_default' => false]
        );

        $response = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/currencies/{$inr->id}", [
                'is_default' => true,
                'name' => 'Indian Rupee (Updated)',
            ]);

        $response->assertStatus(200);

        $this->assertTrue($inr->fresh()->is_default);
        $this->assertTrue($inr->fresh()->is_active);
        $this->assertFalse($usd->fresh()->is_default);
        $this->assertTrue($usd->fresh()->is_active); // Previous default stays active

        $this->assertEquals('INR', PlatformSetting::where('key', 'default_currency')->first()?->value);
    }

    public function test_cannot_deactivate_primary_currency(): void
    {
        $usd = Currency::firstOrCreate(
            ['code' => 'USD'],
            ['symbol' => '$', 'name' => 'US Dollar', 'payment_gateway' => 'stripe', 'is_active' => true, 'is_default' => true]
        );
        $usd->update(['is_default' => true, 'is_active' => true]);

        $response = $this->actingAs($this->admin, 'admin')
            ->putJson("/api/admin/currencies/{$usd->id}", [
                'is_active' => false,
            ]);

        $response->assertStatus(200);
        // Default currency cannot be deactivated
        $this->assertTrue($usd->fresh()->is_active);
    }

    public function test_cannot_delete_primary_currency(): void
    {
        $usd = Currency::firstOrCreate(
            ['code' => 'USD'],
            ['symbol' => '$', 'name' => 'US Dollar', 'payment_gateway' => 'stripe', 'is_active' => true, 'is_default' => true]
        );
        $usd->update(['is_default' => true, 'is_active' => true]);

        $response = $this->actingAs($this->admin, 'admin')
            ->deleteJson("/api/admin/currencies/{$usd->id}");

        $response->assertStatus(400);
        $response->assertJsonFragment([
            'message' => 'Default currency cannot be deleted.'
        ]);
        $this->assertDatabaseHas('currencies', ['id' => $usd->id]);
    }

    public function test_cannot_delete_currency_linked_to_plans_or_tenants(): void
    {
        $eur = Currency::firstOrCreate(
            ['code' => 'EUR'],
            ['symbol' => '€', 'name' => 'Euro', 'payment_gateway' => 'stripe', 'is_active' => true, 'is_default' => false]
        );

        $plan = Plan::create([
            'name' => 'Pro Plan',
            'description' => 'Professional Plan',
            'is_active' => true,
        ]);
        PlanPrice::create([
            'plan_id' => $plan->id,
            'currency_id' => $eur->id,
            'amount' => 2900,
            'billing_interval' => 'month',
        ]);

        $response = $this->actingAs($this->admin, 'admin')
            ->deleteJson("/api/admin/currencies/{$eur->id}");

        $response->assertStatus(400);
        $response->assertJsonFragment([
            'message' => 'This currency is currently linked to plans or active tenant workspaces and cannot be deleted.'
        ]);
    }

    public function test_can_delete_unlinked_non_default_currency(): void
    {
        Currency::where('code', 'JPY')->forceDelete();
        $jpy = Currency::create([
            'code' => 'JPY',
            'symbol' => '¥',
            'name' => 'Japanese Yen',
            'payment_gateway' => 'stripe',
            'is_active' => false,
            'is_default' => false,
        ]);

        $response = $this->actingAs($this->admin, 'admin')
            ->deleteJson("/api/admin/currencies/{$jpy->id}");

        $response->assertStatus(200);
        $this->assertSoftDeleted('currencies', ['id' => $jpy->id]);
    }
}
