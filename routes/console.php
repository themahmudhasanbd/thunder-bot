<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Billing: expire subscriptions, run the dunning ladder and send
// billing reminders. Requires the scheduler cron on the VPS:
// * * * * * cd /var/www/thunder-bot && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('billing:expire-subscriptions')->dailyAt('01:00');
Schedule::command('mcp:prune-tool-calls')->dailyAt('02:00');
