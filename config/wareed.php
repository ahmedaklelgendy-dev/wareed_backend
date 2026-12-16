<?php

return [
    'jwt_secret' => env('JWT_SECRET', 'change-me-to-a-long-random-string'),
    'admin_user_ids' => array_values(array_filter(
        array_map('intval', explode(',', (string) env('ADMIN_USER_IDS', ''))),
        fn (int $id) => $id > 0
    )),
    'followup_interval_minutes' => (int) env('FOLLOWUP_INTERVAL_MINUTES', 30),
    'upload_dir' => env('UPLOAD_DIR') ?: storage_path('app/public/uploads'),
    'sms' => [
        'provider' => env('SMS_PROVIDER', ''),
        'twilio_account_sid' => env('TWILIO_ACCOUNT_SID', ''),
        'twilio_auth_token' => env('TWILIO_AUTH_TOKEN', ''),
        'twilio_from' => env('TWILIO_FROM', ''),
    ],
    'firebase' => [
        'service_account_json' => env('FIREBASE_SERVICE_ACCOUNT_JSON', ''),
        'credentials_path' => env('GOOGLE_APPLICATION_CREDENTIALS', ''),
    ],
];
