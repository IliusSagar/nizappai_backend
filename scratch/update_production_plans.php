<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Currency;
use App\Models\Tenant;
use App\Models\User;

// Deactivate previous temporary test plans
Plan::where('id', '>', 0)->update(['is_active' => false]);

$currencies = Currency::all();
if ($currencies->isEmpty()) {
    $usd = Currency::create([
        'code' => 'USD',
        'symbol' => '$',
        'name' => 'US Dollar',
        'is_active' => true,
        'is_default' => true,
    ]);
    $currencies = collect([$usd]);
}

$productionPlans = [
    [
        'name' => 'Starter',
        'description' => 'Essential omnichannel messaging, team collaboration, and automated conversational flows.',
        'trial_days' => 14,
        'max_team_members' => 3,
        'max_campaigns' => 10,
        'max_channels' => 3,
        'allowed_channels' => [
            'whatsapp' => 1,
            'telegram' => 1,
            'email' => 1,
        ],
        'max_integrations' => 3,
        'allowed_integrations' => [
            'google_sheets',
            'webhooks',
            'google_calendar',
        ],
        'own_crm_access' => true,
        'max_automations' => 10,
        'flow_credits' => 50,
        'monthly_ai_tokens' => 100000,
        'has_flow_templates' => true,
        'sort_order' => 1,
        'is_active' => true,
        'pricing' => [
            'USD' => ['month' => 2900, 'year' => 27900],
            'EUR' => ['month' => 2600, 'year' => 24900],
            'GBP' => ['month' => 2300, 'year' => 21900],
            'INR' => ['month' => 249900, 'year' => 2399000],
        ]
    ],
    [
        'name' => 'Professional',
        'description' => 'Advanced AI intelligence routing, multi-channel gateways, deal pipelines, and team scalability.',
        'trial_days' => 14,
        'max_team_members' => 10,
        'max_campaigns' => 50,
        'max_channels' => 10,
        'allowed_channels' => [
            'whatsapp' => 5,
            'whatsapp_baileys' => 5,
            'telegram' => 5,
            'instagram' => 5,
            'messenger' => 5,
            'sms' => 5,
            'email' => 5,
            'live_chat' => 5,
        ],
        'max_integrations' => 10,
        'allowed_integrations' => [
            'shopify',
            'woocommerce',
            'hubspot',
            'salesforce',
            'zoho',
            'zapier',
            'n8n',
            'google_sheets',
            'google_calendar',
            'zoom',
            'teams',
            'webhooks',
        ],
        'own_crm_access' => true,
        'max_automations' => 50,
        'flow_credits' => 250,
        'monthly_ai_tokens' => 500000,
        'has_flow_templates' => true,
        'sort_order' => 2,
        'is_active' => true,
        'pricing' => [
            'USD' => ['month' => 7900, 'year' => 75000],
            'EUR' => ['month' => 7200, 'year' => 69000],
            'GBP' => ['month' => 6500, 'year' => 62000],
            'INR' => ['month' => 649900, 'year' => 6200000],
        ]
    ],
    [
        'name' => 'Enterprise',
        'description' => 'High-volume throughput, custom webhooks, dedicated SLAs, unlimited scale, and priority AI execution.',
        'trial_days' => 30,
        'max_team_members' => 25,
        'max_campaigns' => 250,
        'max_channels' => 25,
        'allowed_channels' => [
            'whatsapp' => 10,
            'whatsapp_baileys' => 10,
            'telegram' => 10,
            'instagram' => 10,
            'messenger' => 10,
            'sms' => 10,
            'email' => 10,
            'live_chat' => 10,
        ],
        'max_integrations' => 25,
        'allowed_integrations' => [
            'shopify',
            'woocommerce',
            'hubspot',
            'salesforce',
            'zoho',
            'zapier',
            'n8n',
            'google_sheets',
            'google_calendar',
            'zoom',
            'teams',
            'webhooks',
            'ecommerce',
            'meetings',
            'crm',
        ],
        'own_crm_access' => true,
        'max_automations' => 200,
        'flow_credits' => 1000,
        'monthly_ai_tokens' => 2000000,
        'has_flow_templates' => true,
        'sort_order' => 3,
        'is_active' => true,
        'pricing' => [
            'USD' => ['month' => 19900, 'year' => 189000],
            'EUR' => ['month' => 17900, 'year' => 169000],
            'GBP' => ['month' => 15900, 'year' => 149000],
            'INR' => ['month' => 1599900, 'year' => 14999000],
        ]
    ],
];

$createdPlans = [];
foreach ($productionPlans as $pData) {
    $pricing = $pData['pricing'];
    unset($pData['pricing']);

    $plan = Plan::updateOrCreate(
        ['name' => $pData['name']],
        $pData
    );

    // Seed prices for all currencies
    foreach ($currencies as $curr) {
        $pMonth = $pricing[$curr->code]['month'] ?? $pricing['USD']['month'];
        $pYear = $pricing[$curr->code]['year'] ?? $pricing['USD']['year'];

        $stripeMonth = "price_prod_" . strtolower($plan->name) . "_{$curr->code}_m";
        $stripeYear = "price_prod_" . strtolower($plan->name) . "_{$curr->code}_y";

        // Remove old price entries with duplicate stripe IDs if any
        PlanPrice::where('stripe_price_id', $stripeMonth)->where('plan_id', '!=', $plan->id)->delete();
        PlanPrice::where('stripe_price_id', $stripeYear)->where('plan_id', '!=', $plan->id)->delete();

        PlanPrice::updateOrCreate(
            [
                'plan_id' => $plan->id,
                'currency_id' => $curr->id,
                'billing_interval' => 'month',
            ],
            [
                'amount' => $pMonth,
                'stripe_price_id' => $stripeMonth,
            ]
        );

        PlanPrice::updateOrCreate(
            [
                'plan_id' => $plan->id,
                'currency_id' => $curr->id,
                'billing_interval' => 'year',
            ],
            [
                'amount' => $pYear,
                'stripe_price_id' => $stripeYear,
            ]
        );
    }

    $createdPlans[$plan->name] = $plan;
    echo "Configured Plan: {$plan->name} (ID: {$plan->id})\n";
}

// Assign ncodeslab@gmail.com's tenant to Professional
$user = User::where('email', 'ncodeslab@gmail.com')->first();
if ($user && $user->tenant && isset($createdPlans['Professional'])) {
    $user->tenant->update([
        'plan_id' => $createdPlans['Professional']->id,
        'status' => 'active',
    ]);
    echo "Tenant '{$user->tenant->company_name}' assigned to Professional plan (ID: {$createdPlans['Professional']->id}).\n";
}

echo "\nAll production plans successfully configured.\n";
