<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuItem extends Model
{
    protected $fillable = [
        'menu_category_id', 'name', 'description', 'price',
        'is_available', 'is_new', 'tags', 'photo_url', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_available' => 'boolean',
            'is_new'       => 'boolean',
            'tags'         => 'array',
            'price'        => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }

    /** Items that can be ordered right now: item available and its category active. */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_available', true)
            ->whereHas('category', fn (Builder $q) => $q->where('is_active', true));
    }

    public function hasTag(string $tag): bool
    {
        return in_array($tag, $this->tags ?? [], true);
    }
}
