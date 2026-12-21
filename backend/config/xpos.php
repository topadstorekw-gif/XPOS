<?php

return [
    'currency' => env('XPOS_CURRENCY', 'KWD'),
    'decimals' => 3,

    // Currencies offered at setup: code => decimals
    'currencies' => [
        'KWD' => 3, 'SAR' => 2, 'AED' => 2, 'QAR' => 2, 'BHD' => 3, 'OMR' => 3,
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'EGP' => 2, 'JOD' => 3, 'IQD' => 3, 'TRY' => 2,
    ],

    // Maximum discount (%) a user without "sales.below_min_price" may give on a line
    'max_cashier_discount_percent' => (float) env('XPOS_MAX_CASHIER_DISCOUNT', 10),

    // Require an open cash session before selling
    'require_cash_session' => (bool) env('XPOS_REQUIRE_CASH_SESSION', true),

    /*
    | Anti-fraud: manager override lifetime, and the thresholds that raise an instant manager alert
    */
    'fraud' => [
        'override_minutes' => (int) env('XPOS_OVERRIDE_MINUTES', 10),
        'cart_removals' => ['count' => (int) env('XPOS_FRAUD_REMOVALS', 3), 'minutes' => (int) env('XPOS_FRAUD_REMOVALS_MINUTES', 30)],
        'voids' => ['count' => (int) env('XPOS_FRAUD_VOIDS', 2), 'minutes' => (int) env('XPOS_FRAUD_VOIDS_MINUTES', 60)],
        'drawer_opens' => ['count' => (int) env('XPOS_FRAUD_DRAWER_OPENS', 3)], // per shift
    ],

    // Allow selling when stock is not enough (non-IMEI products only)
    'allow_negative_stock' => (bool) env('XPOS_ALLOW_NEGATIVE_STOCK', false),

    /*
    | Payment methods accepted by the API (labels: App\Models\Payment::labels()). Only "cash" enters the drawer.
    | "link" records that the customer paid through a payment link, with its reference: no gateway is connected.
    */
    'payment_methods' => ['cash', 'knet', 'transfer', 'wamd', 'link'],          // from customers: sales, receipts, repair deposits
    'payout_methods' => ['cash', 'knet', 'transfer', 'wamd'],                   // paid out: suppliers, purchases, expenses, used devices
    'refund_methods' => ['cash', 'knet', 'transfer', 'wamd', 'link', 'credit'], // sales returns (credit = kept on the customer's account)

    'invoice_public_url' => env('XPOS_INVOICE_PUBLIC_URL', env('APP_URL').'/i'),
    // Repair quote / approval page sent to the customer: /r/{token}
    'repair_public_url' => env('XPOS_REPAIR_PUBLIC_URL', env('APP_URL').'/r'),

    // Printed under every invoice (A4 + 80mm). Can be overridden per company with the "invoice.terms" setting.
    'invoice_terms' => env('XPOS_INVOICE_TERMS', 'الاستبدال خلال 3 أيام والاسترجاع خلال 14 يوماً من تاريخ الشراء بشرط إبراز الفاتورة وسلامة المنتج وتغليفه الأصلي. الأجهزة المفتوحة والمفعّلة تخضع لضمان الوكيل فقط.'),

    // A customer is "late" when a completed invoice still has a due amount after this many days
    'overdue_days' => (int) env('XPOS_OVERDUE_DAYS', 30),

    'whatsapp' => [
        'enabled'  => (bool) env('WHATSAPP_ENABLED', false),
        'driver'   => env('WHATSAPP_DRIVER', 'log'), // log, webhook, ultramsg, meta
        'auto_send'=> (bool) env('WHATSAPP_AUTO_SEND', true),
        'country_code' => env('WHATSAPP_COUNTRY_CODE', '965'),
        'webhook'  => [
            'url'    => env('WHATSAPP_WEBHOOK_URL'),
            'token'  => env('WHATSAPP_WEBHOOK_TOKEN'),
        ],
        'ultramsg' => [
            'instance' => env('ULTRAMSG_INSTANCE'),
            'token'    => env('ULTRAMSG_TOKEN'),
        ],
        'meta' => [
            'phone_number_id' => env('WHATSAPP_META_PHONE_ID'),
            'token'           => env('WHATSAPP_META_TOKEN'),
            'template'        => env('WHATSAPP_META_TEMPLATE', 'invoice_link'),
            'language'        => env('WHATSAPP_META_LANG', 'ar'),
        ],
    ],

    // In-app update (Settings → System update): GitHub releases of this repository
    // Optional CDN purge when the store images or a release are published (Settings → system)
    'cdn' => [
        'cloudflare_zone'  => env('XPOS_CDN_CLOUDFLARE_ZONE'),
        'cloudflare_token' => env('XPOS_CDN_CLOUDFLARE_TOKEN'),
    ],

    'update' => [
        'repo'  => env('XPOS_UPDATE_REPO', 'topadstorekw-gif/XPOS'),
        'token' => env('XPOS_UPDATE_TOKEN'), // only for a private repository
    ],

    'license' => [
        'key'               => env('XPOS_LICENSE_KEY'),
        'server_url'        => env('XPOS_LICENSE_SERVER', 'https://license.example.com'),
        // How often (minutes) to re-validate against the central server
        'check_interval'    => (int) env('XPOS_LICENSE_CHECK_INTERVAL', 15),
        // How long (minutes) the system keeps working when the license server is unreachable
        'grace_minutes'     => (int) env('XPOS_LICENSE_GRACE_MINUTES', 120),
        'cache_path'        => storage_path('app/private/.license'),
        // Development only. Customer builds use the key hard-coded in LicenseKeys::PUBLIC_KEY
        'public_key'        => env('XPOS_LICENSE_PUBLIC_KEY'),
        // Disable ONLY for local development / tests. Ignored in encoded builds.
        'enforce'           => (bool) env('XPOS_LICENSE_ENFORCE', true),

        // ---- Central license server mode (License Admin panel + POST /licenses/verify)
        // Only on the vendor's own installation. The private key never ships to customers.
        'server_mode'       => (bool) env('XPOS_LICENSE_SERVER_MODE', false),
        'private_key'       => env('XPOS_LICENSE_PRIVATE_KEY'), // base64 Ed25519 secret key (64 bytes)
        'answer_valid_hours' => (int) env('XPOS_LICENSE_ANSWER_HOURS', 72),
    ],

    // Requests per minute (per user, or per IP before login)
    'rate_limits' => [
        'login' => (int) env('XPOS_RATE_LOGIN', 10),
        'api' => (int) env('XPOS_RATE_API', 300),
        'search' => (int) env('XPOS_RATE_SEARCH', 120),
        'sensitive' => (int) env('XPOS_RATE_SENSITIVE', 60),
    ],
];
