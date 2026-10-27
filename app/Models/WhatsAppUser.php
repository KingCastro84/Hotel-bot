<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppUser extends Model
{
    use HasFactory;

    protected $fillable = [
        'phone_number',
        'name',
        'current_state',
        'last_active_at',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'whats_app_user_id');
    }
}