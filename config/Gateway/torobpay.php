<?php

return [
    'enabled' => env('TOROBPAY_ENABLED', true),
    'API_BASE_URL' => env('TOROBPAY_API_BASE_URL', 'https://cpg.torobpay.com'),
    'client_id' => env('TOROBPAY_CLIENT_ID'),
    'client_secret' => env('TOROBPAY_CLIENT_SECRET'),
    'username' => env('TOROBPAY_USERNAME'),
    'password' => env('TOROBPAY_PASSWORD'),
    'ORDER_CALLBACK_URL' => env('TOROBPAY_CALLBACK_URL', rtrim(env('APP_URL', ''), '/') . '/api/v1/payment/torobpay'),
];
