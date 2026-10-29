<?php

namespace App\Support;

class Money
{
    /** Format whole shillings, e.g. 1250 becomes "KES 1,250". */
    public static function format(int $amount): string
    {
        $sign = $amount < 0 ? '-' : '';

        return $sign . config('restaurant.currency', 'KES') . ' ' . number_format(abs($amount));
    }
}
