<?php

use App\Http\Controllers\DataExportController;
use App\Http\Controllers\TelegramAuthController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/transactions/export/csv', [DataExportController::class, 'transactionsCsv'])
    ->name('exports.transactions.csv');

Route::get('/auth/telegram/callback', [TelegramAuthController::class, 'callback'])
    ->name('auth.telegram.callback');

Route::post('/webhooks/telegram', [TelegramWebhookController::class, 'handle'])
    ->name('webhooks.telegram');
