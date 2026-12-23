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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'ecommerce_api' => [
        'key' => env('ECOMMERCE_API_KEY'),
    ],

    // Off switch for QueueAutoMarketplaceSync — when enabled, every product
    // edit auto-queues a debounced push/deactivate to every shop that
    // product is already published on, instead of requiring a manual "Push"
    // click. Defaults to off so this ships dark; flip on with one env var,
    // no redeploy needed either way.
    'marketplace_sync' => [
        'auto_enabled' => env('MARKETPLACE_AUTO_SYNC', false),
    ],

    // Product Matching: nightly read-only listing sync of every shop with a
    // linked seller account (WooCommerce always) + auto-match + score
    // suggestions — see App\Services\Marketplace\Listings\MarketplaceListingSyncSchedule.
    // Needs `php artisan schedule:run` in cron every minute.
    'marketplace_listing_sync' => [
        'schedule_enabled' => env('MARKETPLACE_LISTING_SYNC_SCHEDULE', true),
        'schedule_time' => env('MARKETPLACE_LISTING_SYNC_TIME', '02:00'),
        'timezone' => 'Asia/Bangkok',
    ],

    // Product Matching "รายละเอียด": how long a fetched marketplace listing
    // detail (marketplace_listing_details) is served from the table before
    // opening it fetches again — see MarketplaceListingDetailService.
    'marketplace_listing_details' => [
        'ttl_hours' => (int) env('MARKETPLACE_LISTING_DETAILS_TTL_HOURS', 24),
        // nightly refresh of every listing's detail — see MarketplaceListingDetailsSchedule
        'schedule_enabled' => env('MARKETPLACE_LISTING_DETAILS_SCHEDULE', true),
        'schedule_time' => env('MARKETPLACE_LISTING_DETAILS_TIME', '03:00'),
        'timezone' => 'Asia/Bangkok',
    ],

    'lazada' => [
        'base_url' => env('LAZADA_API_BASE_URL', 'https://api.lazada.co.th/rest'),
        // Lazada Access Token page: OAuth + /auth/token/* live on auth.lazada.com,
        // seller APIs on the seller's country host
        'auth_host' => env('LAZADA_AUTH_HOST', 'https://auth.lazada.com'),
        'api_hosts' => [
            'th' => 'https://api.lazada.co.th/rest',
            'my' => 'https://api.lazada.com.my/rest',
            'sg' => 'https://api.lazada.sg/rest',
            'ph' => 'https://api.lazada.com.ph/rest',
            'vn' => 'https://api.lazada.vn/rest',
            'id' => 'https://api.lazada.co.id/rest',
        ],
    ],

    'shopee' => [
        'base_url' => env('SHOPEE_API_BASE_URL', 'https://partner.shopeemobile.com'),
        // API hosts per MarketplaceApp environment (Shopee Access Token page)
        'hosts' => [
            'live' => env('SHOPEE_LIVE_HOST', 'https://partner.shopeemobile.com'),
            'test' => env('SHOPEE_TEST_HOST', 'https://partner.test-stg.shopeemobile.com'),
        ],
    ],

    // Unlike lazada/shopee (whose app_key/app_secret live per-seller-account
    // in n8n's tables — see LazadaSellerAccount/ShopeeSellerAccount), TikTok
    // Shop uses one Partner app shared across every connected seller: the
    // per-seller n8n row (tiktok_tokens) only carries access_token/
    // shops_cipher, not app credentials. app_key/app_secret here are that
    // single Partner app's own credentials, registered once in TikTok Shop
    // Partner Center — needed before TikTokClient can sign a single request.
    'tiktok' => [
        'base_url' => env('TIKTOK_API_BASE_URL', 'https://open-api.tiktokglobalshop.com'),
        // TikTok Access Token page: seller authorise page + token get/refresh
        'services_host' => env('TIKTOK_SERVICES_HOST', 'https://services.tiktokshop.com'),
        'auth_host' => env('TIKTOK_AUTH_HOST', 'https://auth.tiktok-shops.com'),
        'app_key' => env('TIKTOK_APP_KEY'),
        'app_secret' => env('TIKTOK_APP_SECRET'),
    ],

    // Single site's credentials, not yet a per-shop model like the other
    // three marketplaces (see WooCommerceProductSyncService::forShop()'s
    // docblock). Two separate credential pairs are needed:
    // consumer_key/consumer_secret (WooCommerce's own REST API, wc/v3 only)
    // for products/categories, and wp_username/wp_app_password (a WordPress
    // core Application Password, NOT the WooCommerce key) for the Media
    // Library API (wp/v2/media) — confirmed live, 2026-08-20: the WooCommerce
    // key gets a 401 rest_cannot_create against wp/v2/media even though it
    // works fine for every wc/v3 call.
    'woocommerce' => [
        'url' => env('WOOCOMMERCE_URL'),
        'consumer_key' => env('WOOCOMMERCE_CONSUMER_KEY'),
        'consumer_secret' => env('WOOCOMMERCE_CONSUMER_SECRET'),
        'wp_username' => env('WOOCOMMERCE_WP_USERNAME'),
        'wp_app_password' => env('WOOCOMMERCE_WP_APP_PASSWORD'),
    ],

    // Direct MySQL access to the same WordPress/WooCommerce site's database
    // (TranslatePress's translation tables aren't exposed by any REST API —
    // see TranslatePressTranslationSyncService's docblock). MySQL there only
    // binds to localhost, so it's only reachable through an SSH tunnel —
    // WordPressTunnel opens it before WordPressDatabase connects.
    'wordpress_db' => [
        'ssh_host' => env('WORDPRESS_SSH_HOST'),
        'ssh_port' => env('WORDPRESS_SSH_PORT', 22),
        'ssh_username' => env('WORDPRESS_SSH_USERNAME'),
        'ssh_password' => env('WORDPRESS_SSH_PASSWORD'),
        'db_host' => env('WORDPRESS_DB_HOST', 'localhost'),
        'db_port' => env('WORDPRESS_DB_PORT', 3306),
        'db_database' => env('WORDPRESS_DB_DATABASE'),
        'db_username' => env('WORDPRESS_DB_USERNAME'),
        'db_password' => env('WORDPRESS_DB_PASSWORD'),
    ],

    // Lark Base (Bitable) employee directory — the "ดึงข้อมูล" button on
    // the create-user dialog looks an employee up by PRS_NO here (see
    // App\Services\Lark\LarkEmployeeDirectory).
    'lark' => [
        'base_url' => env('LARK_BASE_URL', 'https://open.larksuite.com/open-apis'),
        'app_id' => env('LARK_APP_ID_BASE_API'),
        'app_secret' => env('LARK_APP_SECRET_BASE_API'),
        'employee_app_token' => env('LARK_BASE_APP_TOKEN'),
        'employee_table_id' => env('LARK_BASE_TABLE_ID'),
        // a second Lark app, with Directory access: the "ดึงข้อมูล" button also finds the
        // employee in Lark's directory (employees/search) for their Lark id and enterprise email
        // (users.lark_employee_id / lark_enterprise_email)
        'directory_app_id' => env('LARK_APP_ID_EMP'),
        'directory_app_secret' => env('LARK_APP_SECRET_EMP'),
    ],

];
