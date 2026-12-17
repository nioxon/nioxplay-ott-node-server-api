<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Local in-bus edge box automated telemetry & sync pipeline
Schedule::command('niox:edge-heartbeat')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('niox:sync')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('ads:flush-unsynced')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('ott:sync-cloud')
    ->everyThirtyMinutes()
    ->withoutOverlapping();
