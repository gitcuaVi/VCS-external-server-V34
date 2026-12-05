<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('system-health:check')
    ->everyMinute()
    ->withoutOverlapping(2);
Schedule::command('system-health:queue')
    ->everyMinute()
    ->withoutOverlapping(2);
Schedule::command('rocketchat-audit:sync --limit=100')
    ->everyMinute()
    ->withoutOverlapping(5);
Schedule::command('freshdesk-spool:recover --limit=500')
    ->everyMinute()
    ->withoutOverlapping(5);
Schedule::command('ticket-events:recover-processing --limit=500')
    ->everyMinute()
    ->withoutOverlapping(5);
Schedule::command('sla-overdue:scan --limit=500')
    ->everyMinute()
    ->withoutOverlapping(5);
Schedule::command('freshdesk-spool:gc --limit=1000')
    ->everyMinute()
    ->withoutOverlapping(5);
// Retention for outbound operations, webhook receipts and Rocket.Chat history
// (config/retention.php). Replaces the former rocketchat-audit:prune schedule.
Schedule::command('data:prune')
    ->dailyAt('02:30')
    ->withoutOverlapping(60);
