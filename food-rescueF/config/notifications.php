<?php

return [
    // Hours before donation expiration when administrators and donors are warned.
    'near_expiration_hours' => max(1, (int) env('DONATION_NEAR_EXPIRATION_HOURS', 24)),

    // Minutes a volunteer has to accept an assigned delivery before deadline expiration.
    'volunteer_acceptance_deadline_minutes' => max(5, (int) env('VOLUNTEER_ACCEPTANCE_DEADLINE_MINUTES', 30)),

    // Minutes after one party confirms handover/delivery before alerting admins of a confirmation delay.
    'dual_confirmation_delay_minutes' => max(5, (int) env('DUAL_CONFIRMATION_DELAY_MINUTES', 30)),

    // Minutes a delivery can remain in on_the_way/picked_up/in_delivery without progress before alerting admins.
    'stuck_delivery_minutes' => max(15, (int) env('STUCK_DELIVERY_MINUTES', 90)),

    // Consecutive invalid handover/delivery OTP attempts that trigger an operational security alert to admins.
    'otp_failure_alert_threshold' => max(2, (int) env('OTP_FAILURE_ALERT_THRESHOLD', 3)),

    // Queue name dedicated to queued notifications and real-time broadcasts.
    'queue' => env('NOTIFICATIONS_QUEUE', 'notifications'),

    // Whether to dispatch real-time broadcast channel alongside persistent database storage.
    'broadcast_enabled' => filter_var(env('NOTIFICATIONS_BROADCAST_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
];
