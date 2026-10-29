<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer, identified by their WhatsApp number.
 */
class WhatsAppUser extends Model
{
    use HasFactory;

    protected $fillable = [
        'phone_number',
        'name',
        'current_state',
        'last_active_at',
        'language',
        'default_address',
        'credit_limit',
        'dietary_preferences',
        'state_data',
        'marketing_opt_in',
        'last_order_at',
    ];

    protected function casts(): array
    {
        return [
            'last_active_at'      => 'datetime',
            'last_order_at'       => 'datetime',
            'dietary_preferences' => 'array',
            'state_data'          => 'array',
            'marketing_opt_in'    => 'boolean',
            'credit_limit'        => 'integer',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'whats_app_user_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'whats_app_user_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'whats_app_user_id');
    }

    /** Positive: customer owes us. Negative: we owe the customer. Zero: settled. */
    public function balance(): int
    {
        return (int) $this->ledgerEntries()->sum('amount');
    }
}
