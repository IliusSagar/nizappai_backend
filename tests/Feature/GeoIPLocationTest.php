<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Tenant;
use App\Models\User;
use App\Services\GeoIPService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class GeoIPLocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::updateOrCreate(
            ['code' => 'USD'],
            [
                'symbol' => '$',
                'name' => 'US Dollar',
                'payment_gateway' => 'paypal',
                'is_active' => true,
                'is_default' => true,
            ]
        );

        Currency::updateOrCreate(
            ['code' => 'INR'],
            [
                'symbol' => '₹',
                'name' => 'Indian Rupee',
                'payment_gateway' => 'razorpay',
                'is_active' => true,
                'is_default' => false,
            ]
        );

        Currency::updateOrCreate(
            ['code' => 'GBP'],
            [
                'symbol' => '£',
                'name' => 'British Pound',
                'payment_gateway' => 'stripe',
                'is_active' => true,
                'is_default' => false,
            ]
        );
    }

    public function test_cloudflare_header_resolves_inr_for_india(): void
    {
        $geoService = app(GeoIPService::class);
        $request = Request::create('/billing/plans', 'GET', [], [], [], [
            'HTTP_CF_IPCOUNTRY' => 'IN',
        ]);

        $country = $geoService->detectCountry($request);
        $this->assertEquals('IN', $country);

        $currency = $geoService->resolveCurrency($request);
        $this->assertEquals('INR', $currency->code);
        $this->assertEquals('₹', $currency->symbol);
        $this->assertEquals('razorpay', $currency->payment_gateway);
    }

    public function test_cloudflare_header_resolves_gbp_for_united_kingdom(): void
    {
        $geoService = app(GeoIPService::class);
        $request = Request::create('/billing/plans', 'GET', [], [], [], [
            'HTTP_CF_IPCOUNTRY' => 'GB',
        ]);

        $country = $geoService->detectCountry($request);
        $this->assertEquals('GB', $country);

        $currency = $geoService->resolveCurrency($request);
        $this->assertEquals('GBP', $currency->code);
        $this->assertEquals('£', $currency->symbol);
    }

    public function test_explicit_currency_query_overrides_detected_location(): void
    {
        $geoService = app(GeoIPService::class);
        $request = Request::create('/billing/plans?currency=USD', 'GET', ['currency' => 'USD'], [], [], [
            'HTTP_CF_IPCOUNTRY' => 'IN',
        ]);

        $currency = $geoService->resolveCurrency($request);
        $this->assertEquals('USD', $currency->code);
    }

    public function test_public_detect_currency_endpoint_returns_location_currency(): void
    {
        $response = $this->withHeaders([
            'CF-IPCountry' => 'IN',
            'CF-Connecting-IP' => '49.36.234.72',
        ])->getJson('/api/public/currency/detect');

        $response->assertStatus(200)
            ->assertJson([
                'country_code' => 'IN',
                'resolved_currency' => [
                    'code' => 'INR',
                    'symbol' => '₹',
                ],
            ]);
    }
}
