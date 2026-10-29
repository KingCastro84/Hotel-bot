<?php

use Illuminate\Support\Facades\Route;

// The WhatsApp webhook lives only in routes/api.php (URL: /api/whatsapp/webhook).
Route::get('/', function () {
    return view('welcome');
});
