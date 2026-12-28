<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (config('app.env') === 'production') {
    Schedule::useCache('database');
}

Schedule::command('sanctum:prune-expired --hours=24')
    ->daily()
    ->onOneServer()
    ->withoutOverlapping(120);

Schedule::command('reports:cleanup-exports --execute')
    ->everyFiveMinutes()
    ->environments(['production'])
    ->onOneServer()
    ->withoutOverlapping(30);

Schedule::command('reports:redispatch-pending --execute')
    ->cron('2-59/5 * * * *')
    ->environments(['production'])
    ->onOneServer()
    ->withoutOverlapping(30);
