<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('monobank:dispatch-syncs')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('recurring:process-due')
    ->dailyAt('08:00');

Schedule::command('currency:sync-rates')
    ->everySixHours();

Schedule::command('reports:send-scheduled')
    ->everyMinute();
