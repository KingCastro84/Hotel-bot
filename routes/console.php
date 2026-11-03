<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Ask Safaricom about M-Pesa payments whose result never arrived. Needs: php artisan schedule:work (or a cron job).
Schedule::command('mpesa:reconcile')->everyMinute()->withoutOverlapping();
