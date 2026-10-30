<?php

namespace App\Support;

class WhatsAppErrors
{
    /** Plain-language advice for the Meta error codes you are most likely to meet. */
    public static function explain(?int $code): string
    {
        return match ($code) {
            190     => 'The access token is expired or invalid. Temporary tokens last about 24 hours: generate a new one in your Meta app under WhatsApp > API Setup and put it in WHATSAPP_TOKEN, then run php artisan config:clear.',
            131030  => 'That number is not on your test recipient list. In Meta go to WhatsApp > API Setup, open the "To" box, choose Manage phone number list, add the number and type in the code WhatsApp sends to it.',
            131047  => 'More than 24 hours have passed since this person last messaged you, so free-form messages are blocked. Ask them to message the bot first, or send the hello_world template.',
            131026  => 'WhatsApp could not deliver to this number. Check that it is a WhatsApp number written with its country code.',
            100     => 'Meta rejected the request. The most common cause is a wrong WHATSAPP_PHONE_ID: use the "Phone number ID" shown in API Setup, not the phone number itself.',
            default => 'Meta returned an error. The message above explains it.',
        };
    }
}
