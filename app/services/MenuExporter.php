<?php

namespace App\Services;

use App\Models\MenuCategory;
use Illuminate\Support\Facades\File;

class MenuExporter
{
    /** Write the whole menu as a CSV that opens in Excel and can be imported again. Returns the item count. */
    public function export(string $path): int
    {
        File::ensureDirectoryExists(dirname($path));

        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");   // so Excel reads accents correctly
        fputcsv($handle, ['category', 'name', 'description', 'price', 'tags', 'available', 'new'], ',', '"', '');

        $count = 0;

        foreach (MenuCategory::orderBy('sort_order')->orderBy('id')->with(['items' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])->get() as $category) {
            foreach ($category->items as $item) {
                fputcsv($handle, [
                    $category->name,
                    $item->name,
                    (string) $item->description,
                    $item->price,
                    implode(';', $item->tags ?? []),
                    $item->is_available ? 'yes' : 'no',
                    $item->is_new ? 'yes' : 'no',
                ], ',', '"', '');

                $count++;
            }
        }

        fclose($handle);

        return $count;
    }
}
