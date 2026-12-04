<?php

use App\Http\Controllers\DataExportController;
use App\Http\Controllers\FamilyInvitationController;
use App\Http\Controllers\MonobankWebhookController;
use App\Http\Controllers\TelegramAuthController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/transactions/export/csv', [DataExportController::class, 'transactionsCsv'])
    ->name('exports.transactions.csv');

Route::get('/family/invite/{token}', [FamilyInvitationController::class, 'show'])
    ->name('family.invitations.show');

Route::post('/family/invite/{token}/accept', [FamilyInvitationController::class, 'accept'])
    ->name('family.invitations.accept');

Route::post('/auth/telegram/start', [TelegramAuthController::class, 'start'])
    ->name('auth.telegram.start');

Route::get('/auth/telegram/status', [TelegramAuthController::class, 'status'])
    ->name('auth.telegram.status');

Route::post('/webhooks/telegram', [TelegramWebhookController::class, 'handle'])
    ->name('webhooks.telegram');

Route::match(['get', 'post'], '/webhooks/monobank/{token}', [MonobankWebhookController::class, 'handle'])
    ->name('webhooks.monobank');
