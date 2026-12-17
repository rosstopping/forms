<?php

return [
    'tiktok_ads' => [
        'operator_id' => env('TIKTOK_ADS_OPERATOR_ID'),
        'app_id' => env('TIKTOK_ADS_APP_ID'),
        'secret' => env('TIKTOK_ADS_SECRET'),
        'report_scope_id' => env('TIKTOK_ADS_REPORT_SCOPE_ID'),
        'sites' => json_decode((string) env('TIKTOK_ADS_SITES', '{}'), true) ?: [],
    ],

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

    'sitewell_agent' => [
        'token_hash' => env('SITEWELL_AGENT_TOKEN_HASH'),
        'user_id' => env('SITEWELL_AGENT_USER_ID'),
        'endpoint' => env('SITEWELL_AGENT_ENDPOINT'),
        'token' => env('SITEWELL_AGENT_TOKEN'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
        'account_token' => env('POSTMARK_ACCOUNT_TOKEN'),
        'api_url' => env('POSTMARK_API_URL', 'https://api.postmarkapp.com'),
        'delivery_enabled' => env('POSTMARK_DELIVERY_ENABLED', false),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'github' => [
        'app_id' => env('GITHUB_APP_ID'),
        'app_slug' => env('GITHUB_APP_SLUG'),
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'private_key' => env('GITHUB_APP_PRIVATE_KEY'),
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
        'api_url' => env('GITHUB_API_URL', 'https://api.github.com'),
        'oauth_url' => env('GITHUB_OAUTH_URL', 'https://github.com/login/oauth'),
    ],

    'netlify' => [
        'token' => env('NETLIFY_ACCESS_TOKEN'),
        'api_url' => env('NETLIFY_API_URL', 'https://api.netlify.com/api/v1'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'api_url' => env('STRIPE_API_URL', 'https://api.stripe.com/v1'),
    ],

    'sitewell' => [
        'pixel_asset_url' => env('SITEWELL_PIXEL_ASSET_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/pixel.js'),
        'pixel_api_url' => env('SITEWELL_PIXEL_API_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/pixel'),
    ],

    'turnstile' => [
        'verify_url' => env('TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
        'connect_timeout' => (int) env('TURNSTILE_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('TURNSTILE_TIMEOUT', 5),
        'marketing' => [
            'enabled' => filter_var(env('MARKETING_TURNSTILE_ENABLED', false), FILTER_VALIDATE_BOOL),
            'site_key' => env('MARKETING_TURNSTILE_SITE_KEY'),
            'secret_key' => env('MARKETING_TURNSTILE_SECRET_KEY'),
            'hostname' => env('MARKETING_TURNSTILE_HOSTNAME'),
        ],
    ],

    'cal' => [
        'webhook_secret' => env('CAL_WEBHOOK_SECRET'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'oauth_url' => env('GOOGLE_OAUTH_URL', 'https://accounts.google.com/o/oauth2/v2/auth'),
        'token_url' => env('GOOGLE_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        'search_console_url' => env('GOOGLE_SEARCH_CONSOLE_URL', 'https://www.googleapis.com/webmasters/v3'),
        'business_profile_account_url' => env('GOOGLE_BUSINESS_PROFILE_ACCOUNT_URL', 'https://mybusinessaccountmanagement.googleapis.com/v1'),
        'business_profile_information_url' => env('GOOGLE_BUSINESS_PROFILE_INFORMATION_URL', 'https://mybusinessbusinessinformation.googleapis.com/v1'),
        'business_profile_v4_url' => env('GOOGLE_BUSINESS_PROFILE_V4_URL', 'https://mybusiness.googleapis.com/v4'),
        'business_profile_performance_url' => env('GOOGLE_BUSINESS_PROFILE_PERFORMANCE_URL', 'https://businessprofileperformance.googleapis.com/v1'),
    ],

    'google_ads' => [
        'client_id' => env('GOOGLE_ADS_CLIENT_ID', env('GOOGLE_CLIENT_ID')),
        'client_secret' => env('GOOGLE_ADS_CLIENT_SECRET', env('GOOGLE_CLIENT_SECRET')),
        'api_url' => env('GOOGLE_ADS_API_URL', 'https://googleads.googleapis.com/v25'),
    ],

    'dataforseo' => [
        'login' => env('DATAFORSEO_LOGIN'),
        'password' => env('DATAFORSEO_PASSWORD'),
        'api_url' => env('DATAFORSEO_API_URL', 'https://api.dataforseo.com/v3'),
        'connect_timeout' => (int) env('DATAFORSEO_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('DATAFORSEO_TIMEOUT', 30),
        'ranked_keywords_limit' => (int) env('DATAFORSEO_RANKED_KEYWORDS_LIMIT', 500),
        'referring_domains_limit' => (int) env('DATAFORSEO_REFERRING_DOMAINS_LIMIT', 250),
        'competitor_audits' => ['ranked_keywords' => 500, 'shared_keywords' => 500, 'missing_keywords' => 500, 'leading_pages' => 20, 'analyse_pages' => 5],
        'backlink_audits' => ['current_links' => 500, 'lost_links' => 200, 'linked_pages' => 100, 'trend_months' => 12, 'gap_domains' => 500, 'competitor_pages' => 20, 'analyse_pages' => 5],
        'competitors_limit' => (int) env('DATAFORSEO_COMPETITORS_LIMIT', 25),
        'refresh_days' => (int) env('DATAFORSEO_REFRESH_DAYS', 7),
        'pending_timeout_minutes' => (int) env('DATAFORSEO_PENDING_TIMEOUT_MINUTES', 30),
        'location_code' => (int) env('DATAFORSEO_LOCATION_CODE', 2826),
        'language_code' => env('DATAFORSEO_LANGUAGE_CODE', 'en'),
        'serp_cache_days' => (int) env('DATAFORSEO_SERP_CACHE_DAYS', 7),
        'serp_live_cost_per_ten' => (float) env('DATAFORSEO_SERP_LIVE_COST_PER_TEN', 0.002),
        'opportunities' => [
            'high_volume_minimum' => (int) env('DATAFORSEO_HIGH_VOLUME_MINIMUM', 100),
            'commercial_volume_minimum' => (int) env('DATAFORSEO_COMMERCIAL_VOLUME_MINIMUM', 20),
            'movement_minimum' => (int) env('DATAFORSEO_MOVEMENT_MINIMUM', 3),
            'per_type_limit' => (int) env('DATAFORSEO_OPPORTUNITIES_PER_TYPE_LIMIT', 10),
            'maximum_results' => (int) env('DATAFORSEO_OPPORTUNITIES_LIMIT', 50),
            'sparse_sample_limit' => (int) env('DATAFORSEO_SPARSE_SAMPLE_OPPORTUNITIES_LIMIT', 3),
        ],
    ],

];
