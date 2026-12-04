<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('monobank:dispatch-syncs')
    ->hourly();

Schedule::command('recurring:process-due')
    ->dailyAt('08:00');

Schedule::command('currency:sync-rates')
    ->everySixHours();

Schedule::command('reports:send-scheduled')
    ->dailyAt('09:00');
