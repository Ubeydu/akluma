<?php

use App\Http\Controllers\PaddleWebhookController;
use App\Http\Middleware\PaddleIpAllowlist;
use App\Http\Middleware\VerifyPaddleSignature;
use Illuminate\Support\Facades\Route;

/*
 * Payment provider webhooks (#985). Registered outside the web group in bootstrap/app.php,
 * so no session, CSRF, locale or activity tracking runs on them. Not localized: Paddle
 * posts to one fixed address, and a redirect would count as a failed delivery.
 */

Route::post('webhooks/paddle', PaddleWebhookController::class)
    ->middleware(['throttle:paddle-webhook', VerifyPaddleSignature::class, PaddleIpAllowlist::class])
    ->name('webhooks.paddle');
