<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Ask Safaricom about M-Pesa payments whose result never arrived. Needs: php artisan schedule:work (or a cron job).
Schedule::command('mpesa:reconcile')->everyMinute()->withoutOverlapping();

// Send the day's sales report to the owner and staff at closing time (restaurant timezone).
Schedule::command('report:daily')->dailyAt(config('restaurant.report_time', '21:30'))->timezone(config('restaurant.timezone'));
