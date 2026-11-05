<?php

namespace App\Console\Commands;

use App\Mail\DailyReportMail;
use App\Services\ReportService;
use App\Services\StaffNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

class DailyReport extends Command
{
    protected $signature = 'report:daily {--date= : The day to report as YYYY-MM-DD (default: today)} {--no-send : Only print the report}';

    protected $description = "Send the day's sales report to the owner by email and to staff on WhatsApp";

    public function handle(ReportService $reports, StaffNotifier $staff): int
    {
        $timezone = config('restaurant.timezone');
        $date     = $this->option('date');

        try {
            $day = $date ? Carbon::createFromFormat('Y-m-d', (string) $date, $timezone)->startOfDay() : now($timezone)->startOfDay();

            if ($date && $day->format('Y-m-d') !== $date) {
                throw new \InvalidArgumentException('rolled over');
            }
        } catch (Throwable) {
            $this->error('Use a date like 2026-11-03.');

            return self::FAILURE;
        }

        $report = $reports->daily($day);
        $text   = $reports->format($report);

        $this->line($text);

        if ($this->option('no-send')) {
            return self::SUCCESS;
        }

        $this->line('');

        $staff->report($text);
        $this->info('Sent to staff on WhatsApp (only those who messaged the bot in the last 24 hours receive it).');

        $email = config('restaurant.report_email');

        if (! $email) {
            $this->warn('No RESTAURANT_REPORT_EMAIL is set, so no email was sent.');

            return self::SUCCESS;
        }

        try {
            Mail::to($email)->send(new DailyReportMail($text, $report['date']->format('j M Y')));
        } catch (Throwable $e) {
            $this->error('The email could not be sent: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info("Emailed to {$email}.");

        return self::SUCCESS;
    }
}
