<?php

use App\Http\Controllers\MpesaController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Middleware\VerifyWhatsAppSignature;
use Illuminate\Support\Facades\Route;

// 1. Handshake route (GET). Meta calls this once when you register the webhook.
Route::get('/whatsapp/webhook', [WhatsAppController::class, 'verifyWebhook']);

// 2. Incoming messages route (POST). Signature-checked so only Meta can post here.
Route::post('/whatsapp/webhook', [WhatsAppController::class, 'handleWebhook'])
    ->middleware(VerifyWhatsAppSignature::class);

// 3. M-Pesa payment results. Safaricom posts here; the secret token in the address is the authentication.
Route::post('/mpesa/callback/{token}', [MpesaController::class, 'callback']);
