<?php

use App\Services\MatchingService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('donations:monitor-expiration')->everyMinute()->withoutOverlapping();
Schedule::command('notifications:monitor-operations')->everyMinute()->withoutOverlapping();
Schedule::command('matching:process-urgent')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('matching:process-urgent', function (MatchingService $matching) {
    $result = $matching->processUrgentAutoApprovals();
    $this->info('Urgent auto-approval processed: '.($result['approved_count'] ?? 0).' request(s) approved.');
})->purpose('Automatically approve urgent food requests when conditional settings allow it');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
