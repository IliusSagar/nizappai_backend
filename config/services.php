<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => null,
    ],

    'ses' => [
        'key' => null,
        'secret' => null,
        'region' => 'us-east-1',
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => null,
            'channel' => null,
        ],
    ],

    'shopify' => [
        'client_id' => env('SHOPIFY_CLIENT_ID', env('SHOPIFY_API_KEY')),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET', env('SHOPIFY_API_SECRET')),
        'redirect_uri' => env('SHOPIFY_REDIRECT_URI', env('SHOPIFY_REDIRECT_URL')),
        'scopes' => env('SHOPIFY_SCOPES', 'read_products,write_products,read_orders,read_customers,read_checkouts,read_inventory,read_draft_orders'),
        'api_version' => env('SHOPIFY_API_VERSION', '2025-01'),
        'webhook_url' => env('SHOPIFY_WEBHOOK_URL'),
    ],

    'woocommerce' => [
        'app_name' => env('WOOCOMMERCE_APP_NAME', env('APP_NAME', 'WhatsOmni')),
        'scopes' => env('WOOCOMMERCE_APP_SCOPES', env('WOOCOMMERCE_SCOPE', 'read_write')),
        'redirect_uri' => env('WOOCOMMERCE_REDIRECT_URI', env('WOOCOMMERCE_CALLBACK_URL')),
        'return_url' => env('WOOCOMMERCE_RETURN_URL'),
        'webhook_url' => env('WOOCOMMERCE_WEBHOOK_URL'),
    ],
];
