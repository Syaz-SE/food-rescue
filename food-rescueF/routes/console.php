<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('donations:monitor-expiration')->everyMinute();
<<<<<<< Updated upstream
=======
Schedule::command('matching:process-urgent')->everyFiveMinutes();
Schedule::command('matching:process-reminders')->everyFifteenMinutes();
Schedule::command('deliveries:process-timeouts')->everyFiveMinutes();
Schedule::command('conflicts:process-timeouts')->everyFiveMinutes();

Artisan::command('matching:process-urgent', function (MatchingService $matching) {
    $result = $matching->processUrgentAutoApprovals();
    $this->info('Urgent auto-approval processed: ' . ($result['approved_count'] ?? 0) . ' request(s) approved.');
})->purpose('Automatically approve urgent food requests when conditional settings allow it');
>>>>>>> Stashed changes

Artisan::command('matching:process-reminders', function (MatchingService $matching) {
    $result = $matching->processDelayedNormalRequestReminders();
    $this->info('Delayed normal request reminders sent: ' . ($result['reminded_count'] ?? 0) . ' request(s).');
})->purpose('Send escalating reminders to admins for delayed normal benefit requests without auto-approving');

Artisan::command('deliveries:process-timeouts', function (MatchingService $matching) {
    $result = $matching->processVolunteerAcceptanceTimeouts();
    $this->info('Volunteer acceptance timeouts processed: ' . ($result['expired_count'] ?? 0) . ' delivery task(s).');
})->purpose('Expire overdue volunteer delivery assignments and notify admins with next suggested volunteer');

Artisan::command('conflicts:process-timeouts', function (MatchingService $matching) {
    $result = $matching->processDualConfirmationTimeouts();
    $this->info('Dual confirmation timeout alerts raised: ' . ($result['flagged_count'] ?? 0) . ' request(s).');
})->purpose('Escalate one-sided handover confirmations that exceed the configured timeout');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
