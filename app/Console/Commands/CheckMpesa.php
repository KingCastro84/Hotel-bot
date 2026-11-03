<?php

namespace App\Console\Commands;

use App\Exceptions\MpesaException;
use App\Services\MpesaClient;
use Illuminate\Console\Command;

class CheckMpesa extends Command
{
    protected $signature = 'mpesa:check {--live : Also log in to Safaricom to prove the consumer key and secret work}';

    protected $description = 'Check the M-Pesa settings and, with --live, the connection to Safaricom';

    public function handle(MpesaClient $client): int
    {
        $this->line('M-Pesa settings');
        $this->line('  Switched on: ' . (config('mpesa.enabled') ? 'yes' : 'NO (MPESA_ENABLED=false)'));
        $this->line('  Environment: ' . config('mpesa.environment') . (config('mpesa.environment') === 'production' ? ' (REAL MONEY)' : ' (test)'));
        $this->line('  Consumer key: ' . (config('mpesa.consumer_key') ? 'set' : 'MISSING'));
        $this->line('  Consumer secret: ' . (config('mpesa.consumer_secret') ? 'set' : 'MISSING'));
        $this->line('  Shortcode: ' . (config('mpesa.shortcode') ?: 'MISSING'));
        $this->line('  Passkey: ' . (config('mpesa.passkey') ? 'set' : 'MISSING'));
        $this->line('  Transaction type: ' . config('mpesa.transaction_type'));
        $this->line('  Money goes to (PartyB): ' . (config('mpesa.party_b') ?: (config('mpesa.shortcode') ?: 'MISSING')));
        $this->line('  Callback token: ' . (config('mpesa.callback_token') ? 'set' : 'MISSING'));
        $this->line('  Callback address: ' . ($client->callbackBase() ?: 'MISSING') . '/api/mpesa/callback/<token>');

        $problems = [];
        $missing  = $client->missingSettings();

        if ($missing !== []) {
            $problems[] = 'Missing or unusable: ' . implode(', ', $missing) . '.';
        }

        if (config('mpesa.transaction_type') === 'CustomerBuyGoodsOnline' && ! config('mpesa.party_b')) {
            $problems[] = 'A till number needs MPESA_PARTY_B set to the till number.';
        }

        if ($this->option('live') && $missing === []) {
            $this->line('');
            $this->line('Live check with Safaricom');

            try {
                $client->accessToken();
                $this->info('  Logged in to Safaricom (' . config('mpesa.environment') . ').');
            } catch (MpesaException $e) {
                $problems[] = $e->getMessage();
            }
        }

        $this->line('');

        if (! config('mpesa.enabled')) {
            $this->warn('Warning: M-Pesa is switched off, so customers will not get payment prompts. Set MPESA_ENABLED=true when ready.');
        }

        foreach ($problems as $problem) {
            $this->error('Problem: ' . $problem);
        }

        if ($problems === []) {
            $this->info('No blocking problems found.');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}
