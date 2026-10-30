<?php

namespace App\Console\Commands;

use App\Services\StaffNotifier;
use App\Services\WhatsAppCloudService;
use App\Support\WhatsAppErrors;
use Illuminate\Console\Command;

class CheckWhatsApp extends Command
{
    protected $signature = 'whatsapp:check {--live : Also ask Meta whether the token and phone number id are valid}';

    protected $description = 'Check the WhatsApp settings and, with --live, the connection to Meta';

    public function handle(WhatsAppCloudService $whatsApp, StaffNotifier $staff): int
    {
        $verifyToken = config('services.whatsapp.verify_token');
        $token       = config('services.whatsapp.access_token');
        $phoneId     = config('services.whatsapp.phone_number_id');
        $appSecret   = config('services.whatsapp.app_secret');
        $sending     = (bool) config('services.whatsapp.send_enabled');
        $signature   = (bool) config('services.whatsapp.verify_signature');
        $staffCount  = count($staff->numbers());

        $this->line('WhatsApp settings');
        $this->line('  Webhook verify token: ' . ($verifyToken ? 'set' : 'MISSING'));
        $this->line('  Access token: ' . ($token ? 'set' : 'MISSING'));
        $this->line('  Phone number ID: ' . ($phoneId ?: 'MISSING'));
        $this->line('  App secret: ' . ($appSecret ? 'set' : 'not set'));
        $this->line('  Sending: ' . ($sending ? 'ON' : 'OFF'));
        $this->line('  Signature check: ' . ($signature ? 'ON' : 'OFF'));
        $this->line("  Staff numbers: {$staffCount}");
        $this->line('  Callback URL path to give Meta: ' . rtrim((string) config('app.url'), '/') . '/api/whatsapp/webhook (replace the start with your tunnel address)');

        $problems = [];
        $warnings = [];

        if (! $verifyToken) {
            $problems[] = 'WHATSAPP_VERIFY_TOKEN is missing, so Meta cannot verify the webhook.';
        }

        if ($sending && (! $token || ! $phoneId)) {
            $problems[] = 'Sending is ON but WHATSAPP_TOKEN or WHATSAPP_PHONE_ID is missing.';
        }

        if ($signature && ! $appSecret) {
            $problems[] = 'WHATSAPP_APP_SECRET is missing while the signature check is ON: every real message from Meta would be rejected.';
        }

        if (! $sending) {
            $warnings[] = 'Sending is OFF, so the bot will not reply on WhatsApp. Set WHATSAPP_SEND_ENABLED=true when you are ready to test.';
        }

        if (! $signature && app()->environment('production')) {
            $warnings[] = 'The signature check is OFF in production. Anyone could post fake messages to your webhook.';
        }

        if ($staffCount === 0) {
            $warnings[] = 'No staff numbers are set, so nobody can use the ! staff commands or receive new-order alerts.';
        }

        if ($this->option('live')) {
            $this->line('');
            $this->line('Live check with Meta');

            if (! $token || ! $phoneId) {
                $problems[] = 'The live check was skipped because the token or phone number id is missing.';
            } else {
                try {
                    $result = $whatsApp->phoneNumberInfo();
                } catch (\Throwable $e) {
                    $result = ['ok' => false, 'error' => ['code' => null, 'message' => 'Could not reach Meta: ' . $e->getMessage()]];
                }

                if ($result['ok']) {
                    $info = $result['data'];
                    $this->info('  Connected to WhatsApp number ' . ($info['display_phone_number'] ?? '?')
                        . ' (' . ($info['verified_name'] ?? 'no name') . '), quality ' . ($info['quality_rating'] ?? 'unknown'));
                } else {
                    $problems[] = 'Meta rejected the credentials: ' . $result['error']['message'];
                    $problems[] = WhatsAppErrors::explain($result['error']['code'] ?? null);
                }
            }
        }

        $this->line('');

        foreach ($warnings as $warning) {
            $this->warn('Warning: ' . $warning);
        }

        foreach ($problems as $problem) {
            $this->error('Problem: ' . $problem);
        }

        if (empty($problems)) {
            $this->info('No blocking problems found.');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}
