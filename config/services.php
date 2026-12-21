<?php

return [
    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'nts' => [
        'service_key' => env('NTS_SERVICE_KEY'),
    ],

    'fcm' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    'toss' => [
        'secret_key' => env('TOSS_SECRET_KEY'),
    ],

    'toss_billing' => [
        'secret_key' => env('TOSS_BILLING_SECRET_KEY'),
    ],

    'sens' => [
        'access_key' => env('NCP_ACCESS_KEY'),
        'secret_key' => env('NCP_SECRET_KEY'),
        'service_id' => env('NCP_SENS_SERVICE_ID'),
        'from' => env('NCP_SENS_FROM'),
    ],

];
