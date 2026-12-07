<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('monobank:dispatch-syncs')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('recurring:process-due')
    ->dailyAt('08:00')
    ->withoutOverlapping();

Schedule::command('currency:sync-rates')
    ->everySixHours()
    ->withoutOverlapping();

Schedule::command('reports:send-scheduled')
    ->everyMinute()
    ->withoutOverlapping();
