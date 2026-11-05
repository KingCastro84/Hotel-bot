<?php

return [
    'name'          => env('RESTAURANT_NAME', 'Migingo Dining'),
    'currency'      => 'KES',
    'timezone'      => env('RESTAURANT_TIMEZONE', 'Africa/Nairobi'),

    // All money in this app is stored as whole Kenya shillings (integers).
    'delivery_fee'  => (int) env('RESTAURANT_DELIVERY_FEE', 150),
    'min_order'     => (int) env('RESTAURANT_MIN_ORDER', 300),
    'support_phone' => env('RESTAURANT_SUPPORT_PHONE', '+254 700 000 000'),

    // Shown to customers who choose M-Pesa. Leave empty until you have a till or paybill.
    'mpesa_till'    => env('RESTAURANT_MPESA_TILL', ''),

    // WhatsApp numbers allowed to use the staff console (commands starting with "!").
    // Comma separated in .env, for example: RESTAURANT_STAFF_NUMBERS=254711111111,254722222222
    'staff_numbers' => array_values(array_filter(array_map(
        fn ($number) => preg_replace('/\D+/', '', $number) ?? '',
        explode(',', (string) env('RESTAURANT_STAFF_NUMBERS', ''))
    ))),

    // The daily sales report is emailed here (needs working MAIL_* settings) and sent to staff on WhatsApp.
    'report_email' => env('RESTAURANT_REPORT_EMAIL'),
    'report_time'  => env('RESTAURANT_REPORT_TIME', '21:30'),

    // Estimated minutes shown after an order is placed.
    'eta_delivery_minutes' => (int) env('RESTAURANT_ETA_DELIVERY', 45),
    'eta_pickup_minutes'   => (int) env('RESTAURANT_ETA_PICKUP', 20),

    // [start hour inclusive, end hour exclusive] in the restaurant timezone.
    'meal_periods'  => [
        'breakfast' => [5, 11],
        'lunch'     => [11, 16],
        'dinner'    => [16, 22],
    ],
];
