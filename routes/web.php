<?php

use App\Http\Controllers\DataExportController;
use Illuminate\Support\Facades\Route;

Route::get('/transactions/export/csv', [DataExportController::class, 'transactionsCsv'])
    ->name('exports.transactions.csv');
