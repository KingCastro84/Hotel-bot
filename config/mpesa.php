<?php

return [
    // Master switch. Keep false until Safaricom credentials are set; the bot then explains
    // M-Pesa payment details in words instead of sending a payment prompt.
    'enabled' => (bool) env('MPESA_ENABLED', false),

    // sandbox (Safaricom test environment) or production (real money)
    'environment' => env('MPESA_ENV', 'sandbox'),

    'consumer_key'    => env('MPESA_CONSUMER_KEY'),
    'consumer_secret' => env('MPESA_CONSUMER_SECRET'),

    // The shortcode (paybill or till head office) and its passkey, from the Daraja portal.
    'shortcode' => env('MPESA_SHORTCODE'),
    'passkey'   => env('MPESA_PASSKEY'),

    // CustomerPayBillOnline for a paybill, CustomerBuyGoodsOnline for a till number.
    'transaction_type' => env('MPESA_TRANSACTION_TYPE', 'CustomerPayBillOnline'),

    // Who receives the money. Leave empty to use the shortcode (paybill). For a till, put the till number here.
    'party_b' => env('MPESA_PARTY_B'),

    // A long random string that is part of the callback address, so only Safaricom (who is told the address) can post to it.
    'callback_token' => env('MPESA_CALLBACK_TOKEN'),

    // Public https address of this app, for example your tunnel address while testing.
    'callback_base_url' => env('MPESA_CALLBACK_BASE_URL'),
];
