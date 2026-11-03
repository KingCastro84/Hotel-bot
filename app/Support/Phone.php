<?php

namespace App\Support;

class Phone
{
    /**
     * Normalise a phone number to the digits-only international form WhatsApp uses.
     * 0712345678, +254 712 345 678 and 712345678 all become 254712345678.
     */
    public static function normalize(string $input): string
    {
        $digits = preg_replace('/\D+/', '', $input) ?? '';

        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            return '254' . substr($digits, 1);
        }

        if (strlen($digits) === 9 && in_array($digits[0], ['7', '1'], true)) {
            return '254' . $digits;
        }

        return $digits;
    }

    /** Friendly local form for showing to customers: 254712345678 becomes 0712345678. */
    public static function local(string $input): string
    {
        $normalized = self::normalize($input);

        return str_starts_with($normalized, '254') && strlen($normalized) === 12
            ? '0' . substr($normalized, 3)
            : $normalized;
    }
}
