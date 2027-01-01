<?php

use Illuminate\Support\Facades\Schedule;

$scheduleMode = (string) config('sync.schedule_mode', 'scheduled');
$cron = (string) config('sync.schedule_cron', '*/15 * * * *');

if ($scheduleMode === 'scheduled') {
    Schedule::command('sync:run-schedule')
        ->cron($cron)
        ->withoutOverlapping()
        ->name('syncdeck-scheduled-run');
}
