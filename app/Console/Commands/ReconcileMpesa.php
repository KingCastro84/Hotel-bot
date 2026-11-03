<?php

namespace App\Console\Commands;

use App\Services\MpesaClient;
use App\Services\MpesaPayments;
use Illuminate\Console\Command;

class ReconcileMpesa extends Command
{
    protected $signature = 'mpesa:reconcile';

    protected $description = 'Ask Safaricom how M-Pesa payment requests ended when their result never reached us';

    public function handle(MpesaClient $client, MpesaPayments $payments): int
    {
        if (! $client->isEnabled()) {
            $this->info('M-Pesa is not switched on, nothing to do.');

            return self::SUCCESS;
        }

        $result = $payments->reconcilePending();

        $this->info("Checked {$result['checked']} pending M-Pesa payment(s), resolved {$result['resolved']}.");

        return self::SUCCESS;
    }
}
