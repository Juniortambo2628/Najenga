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

    // Claude reads floor plans into rooms (docs/plan-drawings.md, phase 2).
    // Without a key, rooms are drawn by hand.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
    ],

    'meta' => [
        'whatsapp_app_id' => env('META_WHATSAPP_APP_ID'),
        'whatsapp_app_secret' => env('META_WHATSAPP_APP_SECRET'),
        'whatsapp_access_token' => env('META_WHATSAPP_ACCESS_TOKEN'),
        'whatsapp_phone_number_id' => env('META_WHATSAPP_PHONE_NUMBER_ID'),
        'whatsapp_verify_token' => env('META_WHATSAPP_VERIFY_TOKEN'),
        'admin_wa_id' => env('NAJENGA_ADMIN_WA_ID'),
        'test_mode' => filter_var(env('NAJENGA_WHATSAPP_TEST_MODE', true), FILTER_VALIDATE_BOOLEAN),
        // The approved template reminders go out as, outside the 24-hour
        // window (docs/setup-planning-and-reminders.md, part 3). Its body
        // takes {{1}} what it is and {{2}} when (and where).
        'whatsapp_reminder_template' => env('META_WHATSAPP_REMINDER_TEMPLATE'),
        // An approved template for weekly reports: {{1}} the project and week, {{2}} the
        // summary, {{3}} the link. Without one, reports go on WhatsApp only inside the 24-hour window.
        'whatsapp_report_template' => env('META_WHATSAPP_REPORT_TEMPLATE'),
        'whatsapp_template_language' => env('META_WHATSAPP_TEMPLATE_LANGUAGE', 'en'),
    ],


    // Google Calendar sync (Settings → Google Calendar). An OAuth client of
    // type "Web application" with the Calendar API on; its redirect URI is
    // APP_URL/settings/google/callback.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'calendar_redirect' => env('GOOGLE_CALENDAR_REDIRECT_URI'),
    ],

];
