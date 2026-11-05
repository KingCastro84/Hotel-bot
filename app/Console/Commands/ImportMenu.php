<?php

namespace App\Console\Commands;

use App\Services\MenuImporter;
use Illuminate\Console\Command;

class ImportMenu extends Command
{
    protected $signature = 'menu:import {path : The menu saved as CSV} {--dry-run : Show what would change without saving} {--prune : Mark items missing from the file as sold out}';

    protected $description = 'Update the menu from a spreadsheet saved as CSV';

    public function handle(MenuImporter $importer): int
    {
        $path = (string) $this->argument('path');

        if (! is_file($path)) {
            $this->error("I could not find the file {$path}");

            return self::FAILURE;
        }

        $result = $importer->import($path, (bool) $this->option('dry-run'), (bool) $this->option('prune'));

        if ($result['errors'] !== []) {
            $this->error('The menu was NOT changed. Please fix these and import again:');

            foreach ($result['errors'] as $error) {
                $this->line('  ' . $error);
            }

            return self::FAILURE;
        }

        foreach (array_slice($result['changes'], 0, 40) as $change) {
            $this->line('  ' . $change);
        }

        if (count($result['changes']) > 40) {
            $this->line('  ... and ' . (count($result['changes']) - 40) . ' more');
        }

        $this->line('');
        $this->info("Items created: {$result['created']}");
        $this->info("Items updated: {$result['updated']}");
        $this->info("Items unchanged: {$result['unchanged']}");
        $this->info("Items withdrawn: {$result['withdrawn']}");
        $this->info("Categories created: {$result['categories_created']}");

        if ($this->option('dry-run')) {
            $this->warn('Dry run: nothing was saved.');
        }

        return self::SUCCESS;
    }
}
