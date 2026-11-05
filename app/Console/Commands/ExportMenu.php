<?php

namespace App\Console\Commands;

use App\Services\MenuExporter;
use Illuminate\Console\Command;

class ExportMenu extends Command
{
    protected $signature = 'menu:export {path? : Where to save the CSV (default: storage/app/menu-export.csv)}';

    protected $description = 'Save the current menu as a CSV that opens in Excel';

    public function handle(MenuExporter $exporter): int
    {
        $path  = (string) ($this->argument('path') ?: storage_path('app/menu-export.csv'));
        $count = $exporter->export($path);

        $this->info("Saved {$count} menu item(s) to {$path}");

        return self::SUCCESS;
    }
}
