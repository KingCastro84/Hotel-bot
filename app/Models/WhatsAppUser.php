<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WhatsAppUser extends Model
{
    use HasFactory;

    protected $fillable = [
        'phone_number',
        'name',
        'current_state',
        'last_active_at',
    ];
}