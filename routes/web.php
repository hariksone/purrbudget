<?php

use App\Http\Controllers\DataExportController;
use App\Http\Controllers\FamilyInvitationController;
use App\Http\Controllers\MonobankWebhookController;
use App\Http\Controllers\TelegramAuthController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/transactions/export/csv', [DataExportController::class, 'transactionsCsv'])
    ->middleware('throttle:30,1')
    ->name('exports.transactions.csv');

Route::get('/family/invite/{token}', [FamilyInvitationController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('family.invitations.show');

Route::post('/family/invite/{token}/accept', [FamilyInvitationController::class, 'accept'])
    ->middleware('throttle:30,1')
    ->name('family.invitations.accept');

Route::post('/auth/telegram/start', [TelegramAuthController::class, 'start'])
    ->middleware('throttle:20,1')
    ->name('auth.telegram.start');

Route::get('/auth/telegram/status', [TelegramAuthController::class, 'status'])
    ->middleware('throttle:60,1')
    ->name('auth.telegram.status');

Route::post('/webhooks/telegram', [TelegramWebhookController::class, 'handle'])
    ->name('webhooks.telegram');

Route::match(['get', 'post'], '/webhooks/monobank/{token}', [MonobankWebhookController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('webhooks.monobank');
