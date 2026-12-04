<?php

use App\Http\Controllers\DataExportController;
use App\Http\Controllers\TelegramAuthController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/transactions/export/csv', [DataExportController::class, 'transactionsCsv'])
    ->name('exports.transactions.csv');

Route::post('/auth/telegram/start', [TelegramAuthController::class, 'start'])
    ->name('auth.telegram.start');

Route::get('/auth/telegram/status', [TelegramAuthController::class, 'status'])
    ->name('auth.telegram.status');

Route::post('/webhooks/telegram', [TelegramWebhookController::class, 'handle'])
    ->name('webhooks.telegram');
