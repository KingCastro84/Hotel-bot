<?php

namespace App\Console\Commands;

use App\Exceptions\MpesaException;
use App\Services\MpesaClient;
use App\Support\Phone;
use Illuminate\Console\Command;

class MpesaTestPush extends Command
{
    protected $signature = 'mpesa:test-push {phone : Number to charge, for example 0712345678} {amount=1 : Whole shillings}';

    protected $description = 'Send one M-Pesa payment prompt that is not tied to an order, to test the connection';

    public function handle(MpesaClient $client): int
    {
        if (! $client->isEnabled()) {
            $this->error('M-Pesa is not switched on or is missing settings. Run php artisan mpesa:check to see what is missing.');

            return self::FAILURE;
        }

        $phone  = Phone::normalize((string) $this->argument('phone'));
        $amount = (int) $this->argument('amount');

        if (! preg_match('/^254[17]\d{8}$/', $phone)) {
            $this->error('That does not look like a Safaricom number. Use a format like 0712345678.');

            return self::FAILURE;
        }

        if ($amount < 1) {
            $this->error('The amount must be at least 1 shilling.');

            return self::FAILURE;
        }

        try {
            $response = $client->stkPush($phone, $amount, 'TEST', 'Test payment');
        } catch (MpesaException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Accepted by Safaricom. CheckoutRequestID: ' . $response['CheckoutRequestID']);
        $this->line((string) ($response['CustomerMessage'] ?? ''));
        $this->line('This test is not tied to an order. When Safaricom answers, the result is written to storage/logs/laravel.log as "M-Pesa callback for a request this app did not make".');

        return self::SUCCESS;
    }
}
