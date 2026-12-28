<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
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

    'whatsapp' => [
        'token' => env('WHATSAPP_CLOUD_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'waba_id' => env('WHATSAPP_WABA_ID'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v20.0'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    ],

    'termii' => [
        'api_key' => env('TERMII_API_KEY'),
        'sender_id' => env('TERMII_SENDER_ID'),
        'base_url' => env('TERMII_BASE_URL', 'https://api.ng.termii.com'),
        'channel' => env('TERMII_CHANNEL', 'generic'),
    ],

    'payment_provider' => env('PAYMENT_PROVIDER', 'paystack'),

    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        'public_key' => env('PAYSTACK_PUBLIC_KEY'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
        'growth_plan_code' => env('PAYSTACK_GROWTH_PLAN_CODE'),
        'business_plan_code' => env('PAYSTACK_BUSINESS_PLAN_CODE'),
        'enterprise_plan_code' => env('PAYSTACK_ENTERPRISE_PLAN_CODE'),
    ],

    'bachs' => [
        'secret_key' => env('BACHS_SECRET_KEY'),
        'webhook_secret' => env('BACHS_WEBHOOK_SECRET'),
        'base_url' => env('BACHS_BASE_URL'),
        'growth_product_id' => env('BACHS_GROWTH_PRODUCT_ID'),
        'business_product_id' => env('BACHS_BUSINESS_PRODUCT_ID'),
        'enterprise_product_id' => env('BACHS_ENTERPRISE_PRODUCT_ID'),
    ],

    'flutterwave' => [
        'secret_key' => env('FLUTTERWAVE_SECRET_KEY'),
        'public_key' => env('FLUTTERWAVE_PUBLIC_KEY'),
        'webhook_hash' => env('FLUTTERWAVE_WEBHOOK_HASH'),
        'base_url' => env('FLUTTERWAVE_BASE_URL', 'https://api.flutterwave.com/v3'),
        'growth_plan_id' => env('FLUTTERWAVE_GROWTH_PLAN_ID'),
        'business_plan_id' => env('FLUTTERWAVE_BUSINESS_PLAN_ID'),
        'enterprise_plan_id' => env('FLUTTERWAVE_ENTERPRISE_PLAN_ID'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env(
            'GOOGLE_REDIRECT_URI',
            rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/').'/api/auth/oauth/google/callback'
        ),
        'contacts_redirect' => env(
            'GOOGLE_CONTACTS_REDIRECT_URI',
            rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/').'/api/customers/import/oauth/google/callback'
        ),
    ],

    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'tenant' => env('MICROSOFT_TENANT_ID', 'common'),
        'redirect' => env(
            'MICROSOFT_CONTACTS_REDIRECT_URI',
            rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/').'/api/customers/import/oauth/microsoft/callback'
        ),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env(
            'GITHUB_REDIRECT_URI',
            rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/').'/api/auth/oauth/github/callback'
        ),
    ],

    'ai' => [
        'enabled' => (bool) env('AI_INVOICING_ENABLED', false),
        'assistant_name' => env('AI_ASSISTANT_NAME', 'Judith'),
        'provider' => env('AI_PROVIDER', 'gemini'),
        'timeout' => (int) env('AI_TIMEOUT_SECONDS', 20),
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        ],
        'openai' => [
            'api_key' => env('OPENAI_API_KEY'),
            'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
            'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        ],
        'deepseek' => [
            'api_key' => env('DEEPSEEK_API_KEY'),
            'model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
            'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/v1'),
        ],
        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-4-6'),
            'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
        ],
        'groq' => [
            'api_key' => env('GROQ_API_KEY'),
            'model' => env('GROQ_MODEL', 'llama-3.1-8b-instant'),
            'base_url' => env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'),
        ],
        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY'),
            'model' => env('OPENROUTER_MODEL', 'meta-llama/llama-3.3-70b-instruct:free'),
            'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
        ],
        'tiers' => [
            'free' => [
                'provider' => env('AI_TIER_FREE_PROVIDER'),
                'model' => env('AI_TIER_FREE_MODEL'),
                'api_key' => env('AI_TIER_FREE_API_KEY'),
                'base_url' => env('AI_TIER_FREE_BASE_URL'),
            ],
            'low' => [
                'provider' => env('AI_TIER_LOW_PROVIDER'),
                'model' => env('AI_TIER_LOW_MODEL'),
                'api_key' => env('AI_TIER_LOW_API_KEY'),
                'base_url' => env('AI_TIER_LOW_BASE_URL'),
            ],
            'high' => [
                'provider' => env('AI_TIER_HIGH_PROVIDER'),
                'model' => env('AI_TIER_HIGH_MODEL'),
                'api_key' => env('AI_TIER_HIGH_API_KEY'),
                'base_url' => env('AI_TIER_HIGH_BASE_URL'),
            ],
        ],
    ],

    'seo' => [
        'spa_index_path' => env('SEO_SPA_INDEX_PATH', ''),
        'spa_index_url' => env('SEO_SPA_INDEX_URL', ''),
    ],

];
