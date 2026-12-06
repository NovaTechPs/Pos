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

    'open_exchange_rates' => [
        'app_id' => env('OPEN_EXCHANGE_RATES_APP_ID'),
        'base_url' => env('OPEN_EXCHANGE_RATES_BASE_URL', 'https://openexchangerates.org/api'),
    ],

    /*
     * bot_token / bot_username: the store bot that stores and their customers link to.
     * system_bot_token / chat_id: a separate bot of the system developer that receives only
     * application errors and daily backup reports; the store bot never sends them. Create each
     * bot with @BotFather, send the system bot a message, then read the chat id from
     * https://api.telegram.org/bot<system token>/getUpdates.
     */
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'system_bot_token' => env('TELEGRAM_SYSTEM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_SYSTEM_CHAT_ID', env('TELEGRAM_CHAT_ID')),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'error_quiet_minutes' => (int) env('TELEGRAM_ERROR_QUIET_MINUTES', 30),
    ],

    // The cashier app's GitHub releases, built by its Release workflow. A token only raises
    // GitHub's rate limit; the repository is public.
    'app_updates' => [
        'repository' => env('APP_UPDATES_REPOSITORY', 'NovaTechPs/Pos-app'),
        'token' => env('APP_UPDATES_GITHUB_TOKEN'),
    ],

];
