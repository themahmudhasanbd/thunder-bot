<?php

/*
 * Thunder Bot payment gateway configuration.
 *
 * UddoktaPay credentials resolve in this order (see UddoktaPayService):
 *   1. platform_settings rows (managed from the admin dashboard)
 *   2. the UDDOKTAPAY_* env values mapped below
 *   3. hardcoded sandbox defaults inside UddoktaPayService
 */

$appUrl = rtrim((string) env('APP_URL', ''), '/');

return [
    'uddoktapay' => [
        'enabled' => env('UDDOKTAPAY_ENABLED', true),
        'sandbox' => env('UDDOKTAPAY_SANDBOX', true),
        'base_url' => env('UDDOKTAPAY_BASE_URL', 'https://sandbox.uddoktapay.com'),
        'api_key' => env('UDDOKTAPAY_API_KEY', ''),
        'redirect_url' => env('UDDOKTAPAY_REDIRECT_URL', $appUrl.'/client/invoices'),
        'cancel_url' => env('UDDOKTAPAY_CANCEL_URL', $appUrl.'/client/invoices'),
    ],
];
