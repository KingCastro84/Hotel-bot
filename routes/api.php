<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\WhatsAppController;

// 1. Handshake route (GET)
Route::get('/whatsapp/webhook', [WhatsAppController::class, 'verifyWebhook']);

// 2. Incoming Messages route (POST)
Route::post('/whatsapp/webhook', [WhatsAppController::class, 'handleWebhook']);