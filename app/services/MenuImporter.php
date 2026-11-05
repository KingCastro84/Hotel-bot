<?php

namespace App\Services;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads the menu spreadsheet saved as CSV and updates the database.
 *
 * Items are matched by category and name: new ones are added, changed ones updated, the rest left
 * alone. Nothing is ever deleted (old orders refer to menu items); an item missing from the file
 * can be withdrawn (marked sold out) with $prune. If any row has a problem, nothing is changed.
 */
class MenuImporter
{
    private const SYNONYMS = [
        'item'         => 'name',
        'item name'    => 'name',
        'price (kes)'  => 'price',
        'price (ksh)'  => 'price',
        'tag'          => 'tags',
        'is new'       => 'new',
        'in stock'     => 'available',
        'available?'   => 'available',
    ];

    /**
     * @return array{errors: array<int, string>, rows: array<int, array<string, mixed>>}
     */
    public function parse(string $path): array
    {
        $content = (string) file_get_contents($path);

        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        // Excel sometimes saves CSV in the Windows ANSI encoding instead of UTF-8.
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $delimiter = $this->detectDelimiter($content);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $header = fgetcsv($handle, 0, $delimiter, '"', '');

        if (! $header || $header === [null]) {
            fclose($handle);

            return ['errors' => ['The file is empty.'], 'rows' => []];
        }

        $columns = [];

        foreach ($header as $index => $name) {
            $key = mb_strtolower(trim((string) $name));
            $key = self::SYNONYMS[$key] ?? $key;

            if ($key !== '' && ! isset($columns[$key])) {
                $columns[$key] = $index;
            }
        }

        $missing = array_values(array_diff(['category', 'name', 'price'], array_keys($columns)));

        if ($missing !== []) {
            fclose($handle);

            return ['errors' => ["The first row must contain these column names: category, name, price. Missing: " . implode(', ', $missing) . '.'], 'rows' => []];
        }

        $errors = [];
        $rows   = [];
        $seen   = [];
        $rowNo  = 1;

        while (($record = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $rowNo++;

            if ($record === [null] || $this->allBlank($record)) {
                continue;
            }

            $cell = fn (string $column): string => trim((string) ($record[$columns[$column] ?? -1] ?? ''));

            $problems = [];

            $category = $cell('category');
            $name     = $cell('name');

            if ($category === '' || mb_strlen($category) > 100) {
                $problems[] = 'the category is empty or longer than 100 characters';
            }

            if ($name === '' || mb_strlen($name) > 255) {
                $problems[] = 'the name is empty or longer than 255 characters';
            }

            $price = $this->price($cell('price'), $problemPrice);
            if ($problemPrice) {
                $problems[] = $problemPrice;
            }

            $tags = $this->tags($cell('tags'), $problemTags);
            if ($problemTags) {
                $problems[] = $problemTags;
            }

            $available = $this->boolean($cell('available'), true);
            if ($available === null) {
                $problems[] = "'available' must be yes or no, not '{$cell('available')}'";
            }

            $isNew = $this->boolean($cell('new'), false);
            if ($isNew === null) {
                $problems[] = "'new' must be yes or no, not '{$cell('new')}'";
            }

            $identity = mb_strtolower($category . '|' . $name);

            if ($problems === [] && isset($seen[$identity])) {
                $problems[] = "'{$name}' in '{$category}' is already listed on row {$seen[$identity]}; list it once";
            }

            if ($problems !== []) {
                $errors[] = "Row {$rowNo}: " . implode('; ', $problems) . '.';
                continue;
            }

            $seen[$identity] = $rowNo;

            $rows[] = [
                'category'    => $category,
                'name'        => $name,
                'description' => $cell('description') !== '' ? $cell('description') : null,
                'price'       => $price,
                'tags'        => $tags,
                'available'   => $available,
                'new'         => $isNew,
            ];
        }

        fclose($handle);

        if ($errors === [] && $rows === []) {
            $errors[] = 'The file has a header but no menu rows.';
        }

        return ['errors' => $errors, 'rows' => $rows];
    }

    /**
     * Import a file. With $dryRun nothing is saved. Rows with problems stop everything.
     *
     * @return array{errors: array<int, string>, created: int, updated: int, unchanged: int, withdrawn: int, categories_created: int, changes: array<int, string>}
     */
    public function import(string $path, bool $dryRun = false, bool $prune = false): array
    {
        $parsed = $this->parse($path);

        $summary = ['errors' => $parsed['errors'], 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'withdrawn' => 0, 'categories_created' => 0, 'changes' => []];

        if ($parsed['errors'] !== []) {
            return $summary;
        }

        DB::beginTransaction();

        try {
            $summary = array_merge($summary, $this->apply($parsed['rows'], $prune));

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $summary;
    }

    /* ------------------------------------------------------------------ */

    private function apply(array $rows, bool $prune): array
    {
        $result    = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'withdrawn' => 0, 'categories_created' => 0, 'changes' => []];
        $positions = [];
        $keep      = [];
        $nextSort  = (int) MenuCategory::max('sort_order');

        foreach ($rows as $row) {
            $category = MenuCategory::where('name', $row['category'])->first();

            if (! $category) {
                $category = MenuCategory::create(['name' => $row['category'], 'sort_order' => ++$nextSort, 'is_active' => true]);
                $result['categories_created']++;
            }

            $positions[$category->id] = ($positions[$category->id] ?? 0) + 1;

            $attributes = [
                'description'  => $row['description'],
                'price'        => $row['price'],
                'tags'         => $row['tags'],
                'is_available' => $row['available'],
                'is_new'       => $row['new'],
                'sort_order'   => $positions[$category->id],
            ];

            $item = MenuItem::where('menu_category_id', $category->id)->where('name', $row['name'])->first();

            if (! $item) {
                $item = MenuItem::create(['menu_category_id' => $category->id, 'name' => $row['name']] + $attributes);
                $result['created']++;
                $result['changes'][] = "NEW      {$row['name']} ({$row['category']}) - " . Money::format($row['price']);
            } else {
                $item->fill($attributes);

                if ($item->isDirty()) {
                    $result['changes'][] = "UPDATED  {$row['name']}: " . $this->describeChanges($item);
                    $item->save();
                    $result['updated']++;
                } else {
                    $result['unchanged']++;
                }
            }

            $keep[] = $item->id;
        }

        if ($prune) {
            foreach (MenuItem::whereNotIn('id', $keep)->where('is_available', true)->get() as $item) {
                $item->update(['is_available' => false]);
                $result['withdrawn']++;
                $result['changes'][] = "WITHDRAWN {$item->name} (not in the file, now sold out)";
            }
        }

        return $result;
    }

    private function describeChanges(MenuItem $item): string
    {
        $parts = [];

        foreach ($item->getDirty() as $attribute => $new) {
            if ($attribute === 'updated_at') {
                continue;
            }

            $old = $item->getOriginal($attribute);
            $new = $item->getAttribute($attribute);

            $format = fn ($value) => match (true) {
                is_array($value) => $value === [] ? '(none)' : implode(';', $value),
                is_bool($value)  => $value ? 'yes' : 'no',
                $value === null  => '(none)',
                default          => (string) $value,
            };

            $label = ['is_available' => 'available', 'is_new' => 'new', 'sort_order' => 'position'][$attribute] ?? $attribute;
            $parts[] = "{$label} " . $format($old) . ' -> ' . $format($new);
        }

        return implode(', ', $parts);
    }

    private function detectDelimiter(string $content): string
    {
        $firstLine = strtok($content, "\r\n") ?: '';
        $counts    = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);

        return (string) array_key_first($counts) ?: ',';
    }

    private function allBlank(array $record): bool
    {
        foreach ($record as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function price(string $raw, ?string &$problem): int
    {
        $problem = null;
        $clean   = preg_replace('/(kes|ksh|kshs|sh)\.?/i', '', $raw) ?? $raw;
        $clean   = str_replace([',', ' '], '', $clean);

        if (! preg_match('/^\d+(\.0+)?$/', $clean)) {
            $problem = "the price '{$raw}' must be a whole number of shillings, for example 450";

            return 0;
        }

        $price = (int) $clean;

        if ($price < 1) {
            $problem = 'the price must be at least 1 shilling';
        }

        return $price;
    }

    /** @return array<int, string> */
    private function tags(string $raw, ?string &$problem): array
    {
        $problem = null;
        $tags    = [];

        foreach (preg_split('/[,;|]/', $raw) ?: [] as $tag) {
            $tag = mb_strtolower(trim($tag));

            if ($tag === '') {
                continue;
            }

            if (! preg_match('/^[a-z0-9][a-z0-9 _-]{0,30}$/', $tag)) {
                $problem = "the tag '{$tag}' may only use letters, numbers, spaces, - and _";

                return [];
            }

            $tags[$tag] = $tag;
        }

        return array_values($tags);
    }

    private function boolean(string $raw, bool $default): ?bool
    {
        $value = mb_strtolower(trim($raw));

        if ($value === '') {
            return $default;
        }

        if (in_array($value, ['yes', 'y', 'true', '1', 'available', 'x'], true)) {
            return true;
        }

        if (in_array($value, ['no', 'n', 'false', '0', 'sold out', 'soldout', 'unavailable'], true)) {
            return false;
        }

        return null;
    }
}
