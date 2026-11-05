<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class DailyReportMail extends Mailable
{
    public function __construct(public string $body, public string $dateLabel)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: config('restaurant.name') . " - daily report {$this->dateLabel}");
    }

    public function content(): Content
    {
        return new Content(text: 'emails.daily-report');
    }
}
