<?php

use App\Services\MatchingService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('donations:monitor-expiration')->everyMinute()->withoutOverlapping();
Schedule::command('notifications:monitor-operations')->everyMinute()->withoutOverlapping();
Schedule::command('matching:process-urgent')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('matching:process-reminders')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('matching:process-urgent', function (MatchingService $matching) {
    $result = $matching->processUrgentAutoApprovals();
    $this->info('Urgent auto-approval processed: '.($result['approved_count'] ?? 0).' request(s) approved.');
})->purpose('Automatically approve urgent food requests when conditional settings allow it');

Artisan::command('matching:process-reminders', function (MatchingService $matching) {
    $result = $matching->processDelayedNormalRequestReminders();
    $this->info('Delayed normal request reminders sent: '.($result['reminded_count'] ?? 0).' request(s).');
})->purpose('Send escalating reminders to admins for delayed normal benefit requests without auto-approving');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
