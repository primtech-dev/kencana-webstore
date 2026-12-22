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

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'signature_key' => env('MIDTRANS_SIGNATURE_KEY'),
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
        // Masa berlaku link pembayaran/transaksi Snap (jam)
        'expiry_hours' => (int) env('MIDTRANS_EXPIRY_HOURS', 24),
    ],

    // Gateway WhatsApp (notifikasi pembayaran ke customer)
    'whatsapp' => [
        'api_key' => env('WA_API_KEY'),
        'api_url' => env('WA_API_URL'),
        // Nomor cadangan penerima notifikasi order bila cabang belum mengisi nomornya di backoffice
        'admin_fallback' => env('WA_ADMIN_FALLBACK'),
    ],

    // URL backoffice (tautan di notifikasi WhatsApp ke admin cabang)
    'backoffice_url' => env('APP_URL_BE'),

    // Akun demo untuk review payment gateway: OTP tetap, tanpa kirim WhatsApp.
    'demo_account' => [
        'phone' => env('DEMO_ACCOUNT_PHONE'),
        'otp' => env('DEMO_ACCOUNT_OTP'),
    ],

];
