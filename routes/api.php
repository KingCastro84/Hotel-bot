<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;

// 1. Handshake route (GET)
Route::get('/whatsapp/webhook', function () {
    $verifyToken = 'migingo_guide_secret_token_123';

    $mode = $_GET['hub_mode'] ?? $_GET['hub.mode'] ?? null;
    $token = $_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? null;
    $challenge = $_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? null;

    if ($mode === 'subscribe' && $token === $verifyToken) {
        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    return response('Unauthorized token', 403);
});

// 2. Incoming Messages route (POST)
Route::post('/whatsapp/webhook', function (Request $request) {
    // Log the raw incoming message payload to storage/logs/laravel.log
    Log::info('WhatsApp Webhook Received:', $request->all());

    return response('EVENT_RECEIVED', 200);
});