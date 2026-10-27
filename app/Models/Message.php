<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use HasFactory;

    protected $fillable = [
        'whats_app_user_id',
        'wa_message_id',
        'direction',
        'body',
        'status',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(WhatsAppUser::class, 'whats_app_user_id');
    }
}