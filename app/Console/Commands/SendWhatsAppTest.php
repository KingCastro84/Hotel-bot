<?php

namespace App\Console\Commands;

use App\Services\WhatsAppCloudService;
use App\Support\Phone;
use App\Support\WhatsAppErrors;
use Illuminate\Console\Command;
use Throwable;

class SendWhatsAppTest extends Command
{
    protected $signature = 'whatsapp:send-test {phone : Recipient number, for example 0712345678} {message? : Text to send} {--template : Send Meta\'s hello_world template instead of text}';

    protected $description = 'Send one WhatsApp message to check that outgoing messages work';

    public function handle(WhatsAppCloudService $whatsApp): int
    {
        if (! $whatsApp->isEnabled()) {
            $this->error('Sending is switched off. Set WHATSAPP_SEND_ENABLED=true in .env, run php artisan config:clear, then try again.');

            return self::FAILURE;
        }

        $to = Phone::normalize((string) $this->argument('phone'));

        if ($to === '') {
            $this->error('That does not look like a phone number.');

            return self::FAILURE;
        }

        try {
            $id = $this->option('template')
                ? $whatsApp->sendTemplate($to)
                : $whatsApp->sendText($to, (string) ($this->argument('message') ?: 'Test message from ' . config('restaurant.name') . '.'));
        } catch (Throwable $e) {
            $this->error('Could not reach Meta: ' . $e->getMessage());

            return self::FAILURE;
        }

        if ($id === null) {
            $error = $whatsApp->lastError();

            $this->error('Meta did not accept the message: ' . ($error['message'] ?? 'unknown error'));
            $this->line(WhatsAppErrors::explain($error['code'] ?? null));

            return self::FAILURE;
        }

        $this->info("Sent. WhatsApp message id: {$id}");

        if ($this->option('template')) {
            $this->line('Meta accepted the hello_world template. It should arrive on the phone within a few seconds.');
        } else {
            $this->line('Meta accepted the message. Plain text only reaches people who messaged the bot in the last 24 hours; use --template for a first message.');
        }

        return self::SUCCESS;
    }
}
