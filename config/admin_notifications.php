<?php

return [
    'enabled' => env('ADMIN_NOTIFICATIONS_ENABLED', false),

    'admin_url' => env('ADMIN_PANEL_URL'),

    'channels' => array_filter(array_map('trim', explode(',', env('ADMIN_NOTIFICATIONS_CHANNELS', 'telegram')))),

    'events' => [
        'lead' => env('ADMIN_NOTIFY_LEADS', true),
        'question' => env('ADMIN_NOTIFY_QUESTIONS', true),
        'course_enrollment' => env('ADMIN_NOTIFY_ENROLLMENTS', true),
        'document_purchase' => env('ADMIN_NOTIFY_DOCUMENT_PURCHASES', true),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_ids' => array_filter(array_map('trim', explode(',', (string) env('TELEGRAM_CHAT_IDS', '')))),
        'api_url' => env('TELEGRAM_API_URL', 'https://api.telegram.org'),
        'timeout' => (int) env('TELEGRAM_TIMEOUT', 5),
    ],
];
