<?php

namespace App\Console\Commands;

use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\PlatformSetting;
use App\Notifications\AdminOperationalAlertNotification;
use App\Notifications\DeliveryAssignedNotification;
use App\Services\NotificationDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MonitorOperationalAlerts extends Command
{
    protected $signature = 'notifications:monitor-operations';

    protected $description = 'Monitor overdue urgent requests, expired volunteer acceptance deadlines, dual-confirmation delays, and stuck deliveries';

    public function handle(NotificationDispatcher $dispatcher): int
    {
        $now = now();

        $overdueCount = $this->checkOverdueUrgentRequests($now, $dispatcher);
        $expiredDeadlines = $this->checkExpiredVolunteerDeadlines($now, $dispatcher);
        $delayedConfirmations = $this->checkDelayedDualConfirmations($now, $dispatcher);
        $stuckDeliveries = $this->checkStuckDeliveries($now, $dispatcher);

        $this->info(sprintf(
            'Operational monitor complete: %d overdue urgent, %d expired volunteer deadlines, %d delayed confirmations, %d stuck deliveries.',
            $overdueCount,
            $expiredDeadlines,
            $delayedConfirmations,
            $stuckDeliveries
        ));

        return self::SUCCESS;
    }

    /**
     * 6.6 B: Notify admins when pending requests on urgent donations exceed the allowed processing wait time.
     */
    private function checkOverdueUrgentRequests(Carbon $now, NotificationDispatcher $dispatcher): int
    {
        $config = PlatformSetting::urgentMatchingConfig();
        $expiryCeiling = $now->copy()->addHours($config['urgent_expiry_threshold_hours']);
        $waitCutoff = $now->copy()->subMinutes($config['urgent_admin_wait_minutes']);

        $overdueRequests = FoodRequest::with(['food'])
            ->where('status', 'pending')
            ->where('created_at', '<=', $waitCutoff)
            ->whereHas('food', function ($query) use ($now, $expiryCeiling) {
                $query->whereIn('status', Food::OPEN)
                    ->whereNotNull('expiry_datetime')
                    ->where('expiry_datetime', '>', $now)
                    ->where('expiry_datetime', '<=', $expiryCeiling);
            })
            ->get();

        $alerted = 0;
        foreach ($overdueRequests as $req) {
            $elapsedMinutes = max(1, (int) $req->created_at->diffInMinutes($now));
            $hoursUntilExpiry = $req->food?->expiry_datetime
                ? round(max(0, $now->diffInMinutes($req->food->expiry_datetime, false) / 60), 1)
                : null;
            $urgencyLevel = $hoursUntilExpiry !== null && $hoursUntilExpiry <= 2 ? 'critical' : 'urgent';

            $sent = $dispatcher->sendToAdmins(
                new AdminOperationalAlertNotification('urgent_request_overdue', [
                    'request_id' => $req->id,
                    'food_id' => $req->food_id,
                    'food_title' => $req->food?->title,
                    'urgency_level' => $urgencyLevel,
                    'elapsed_minutes' => $elapsedMinutes,
                    'threshold_minutes' => $config['urgent_admin_wait_minutes'],
                    'hours_until_expiry' => $hoursUntilExpiry,
                ]),
                dedupeKey: "overdue_urgent_request:{$req->id}",
                eventType: 'urgent_request_overdue',
                subjectType: 'food_request',
                subjectId: $req->id,
                meta: ['elapsed_minutes' => $elapsedMinutes, 'urgency_level' => $urgencyLevel],
            );

            if ($sent > 0) {
                $alerted++;
            }
        }

        return $alerted;
    }

    /**
     * 6.4 & Phase 6: Expire unaccepted volunteer delivery assignments past their acceptance deadline
     * and notify both the volunteer and administrators.
     */
    private function checkExpiredVolunteerDeadlines(Carbon $now, NotificationDispatcher $dispatcher): int
    {
        $deadlineMinutes = (int) config('notifications.volunteer_acceptance_deadline_minutes', 30);
        $fallbackCutoff = $now->copy()->subMinutes($deadlineMinutes);

        $candidates = Delivery::query()
            ->where('status', 'awaiting_acceptance')
            ->where(function ($query) use ($now, $fallbackCutoff) {
                $query->where(function ($q) use ($now) {
                    $q->whereNotNull('acceptance_deadline_at')
                        ->where('acceptance_deadline_at', '<=', $now);
                })->orWhere(function ($q) use ($fallbackCutoff) {
                    $q->whereNull('acceptance_deadline_at')
                        ->whereNotNull('assigned_at')
                        ->where('assigned_at', '<=', $fallbackCutoff);
                });
            })
            ->pluck('request_id', 'id');

        $expired = 0;
        foreach ($candidates as $deliveryId => $requestId) {
            $delivery = DB::transaction(function () use ($deliveryId, $requestId, $now, $fallbackCutoff) {
                $req = FoodRequest::lockForUpdate()->find($requestId);
                $del = Delivery::with(['request.food', 'volunteer'])->lockForUpdate()->find($deliveryId);
                if (!$del || $del->status !== 'awaiting_acceptance') {
                    return null;
                }
                $isExpired = ($del->acceptance_deadline_at !== null && $del->acceptance_deadline_at->lte($now))
                    || ($del->acceptance_deadline_at === null && $del->assigned_at !== null && $del->assigned_at->lte($fallbackCutoff));
                if (!$isExpired) {
                    return null;
                }

                $del->update([
                    'status' => 'cancelled',
                    'decline_reason' => 'Volunteer acceptance deadline expired',
                ]);
                if ($del->request) {
                    if ($req && $req->status === 'in_progress') {
                        $req->update(['status' => 'accepted']);
                    }
                    $req?->handoverOtps()->whereNull('verified_at')->delete();
                }

                return $del->fresh(['request.food', 'volunteer']);
            }, 3);

            if (!$delivery) {
                continue;
            }

            $expired++;
            $dispatcher->send(
                $delivery->volunteer,
                new DeliveryAssignedNotification($delivery, 'deadline_expired'),
                dedupeKey: "volunteer_deadline_expired:{$delivery->id}:volunteer",
                eventType: 'volunteer_deadline_expired',
                subjectType: 'delivery',
                subjectId: $delivery->id,
            );
            $dispatcher->sendToAdmins(
                new AdminOperationalAlertNotification('volunteer_acceptance_expired', [
                    'delivery_id' => $delivery->id,
                    'request_id' => $delivery->request_id,
                    'food_id' => $delivery->request?->food_id,
                    'food_title' => $delivery->request?->food?->title,
                    'volunteer_id' => $delivery->volunteer_id,
                    'deadline_at' => $delivery->acceptance_deadline_at?->toIso8601String(),
                ]),
                dedupeKey: "volunteer_deadline_expired:{$delivery->id}:admin",
                eventType: 'volunteer_acceptance_expired',
                subjectType: 'delivery',
                subjectId: $delivery->id,
            );
        }

        return $expired;
    }

    /**
     * 6.6 D: Notify admins when one party confirmed handover/delivery and the counterparty has not confirmed within the delay threshold.
     */
    private function checkDelayedDualConfirmations(Carbon $now, NotificationDispatcher $dispatcher): int
    {
        $delayMinutes = (int) config('notifications.dual_confirmation_delay_minutes', 30);
        $cutoff = $now->copy()->subMinutes($delayMinutes);

        $requests = FoodRequest::with('food')
            ->whereIn('status', FoodRequest::RESERVED)
            ->where(function ($q) {
                $q->whereNull('conflict_status')->orWhere('conflict_status', '!=', 'resolved');
            })
            ->where(function ($query) use ($cutoff) {
                $query->where(function ($q) use ($cutoff) {
                    $q->where('type', 'delivery')
                        ->whereNotNull('donor_confirmed_at')
                        ->where('donor_confirmed_at', '<=', $cutoff)
                        ->whereNull('volunteer_confirmed_pickup_at');
                })->orWhere(function ($q) use ($cutoff) {
                    $q->where('type', 'delivery')
                        ->whereNotNull('volunteer_confirmed_delivery_at')
                        ->where('volunteer_confirmed_delivery_at', '<=', $cutoff)
                        ->whereNull('beneficiary_confirmed_at');
                })->orWhere(function ($q) use ($cutoff) {
                    $q->where('type', 'pickup')
                        ->whereNotNull('donor_confirmed_at')
                        ->where('donor_confirmed_at', '<=', $cutoff)
                        ->whereNull('beneficiary_confirmed_at');
                })->orWhere(function ($q) use ($cutoff) {
                    $q->where('type', 'delivery')
                        ->whereNotNull('volunteer_confirmed_pickup_at')
                        ->where('volunteer_confirmed_pickup_at', '<=', $cutoff)
                        ->whereNull('donor_confirmed_at');
                });
            })
            ->get();

        $alerted = 0;
        foreach ($requests as $req) {
            [$conflictType, $confirmedAt] = match (true) {
                $req->type === 'delivery' && $req->volunteer_confirmed_delivery_at !== null && $req->beneficiary_confirmed_at === null => ['volunteer_without_beneficiary', $req->volunteer_confirmed_delivery_at],
                $req->type === 'delivery' && $req->donor_confirmed_at !== null && $req->volunteer_confirmed_pickup_at === null => ['donor_without_volunteer', $req->donor_confirmed_at],
                $req->type === 'delivery' && $req->volunteer_confirmed_pickup_at !== null && $req->donor_confirmed_at === null => ['volunteer_without_donor', $req->volunteer_confirmed_pickup_at],
                default => ['donor_without_beneficiary', $req->donor_confirmed_at],
            };

            $elapsed = $confirmedAt ? max(1, (int) $confirmedAt->diffInMinutes($now)) : $delayMinutes;

            $sent = $dispatcher->sendToAdmins(
                new AdminOperationalAlertNotification('dual_confirmation_delayed', [
                    'request_id' => $req->id,
                    'food_id' => $req->food_id,
                    'food_title' => $req->food?->title,
                    'conflict_type' => $conflictType,
                    'elapsed_minutes' => $elapsed,
                ]),
                dedupeKey: "dual_confirm_delay:{$req->id}:{$conflictType}",
                eventType: 'dual_confirmation_delayed',
                subjectType: 'food_request',
                subjectId: $req->id,
                meta: ['conflict_type' => $conflictType, 'elapsed_minutes' => $elapsed],
            );

            if ($sent > 0) {
                $alerted++;
            }
        }

        return $alerted;
    }

    /**
     * 6.6 D & Phase 6: Notify admins when an active delivery remains stuck in an intermediate state past the threshold.
     */
    private function checkStuckDeliveries(Carbon $now, NotificationDispatcher $dispatcher): int
    {
        $stuckMinutes = (int) config('notifications.stuck_delivery_minutes', 90);
        $cutoff = $now->copy()->subMinutes($stuckMinutes);

        $deliveries = Delivery::with(['request.food'])
            ->whereIn('status', ['on_the_way', 'picked_up', 'in_delivery'])
            ->where('updated_at', '<=', $cutoff)
            ->whereHas('request', fn ($q) => $q->whereIn('status', FoodRequest::RESERVED))
            ->get();

        $alerted = 0;
        foreach ($deliveries as $delivery) {
            $elapsed = max(1, (int) $delivery->updated_at->diffInMinutes($now));
            $sent = $dispatcher->sendToAdmins(
                new AdminOperationalAlertNotification('delivery_stuck', [
                    'delivery_id' => $delivery->id,
                    'request_id' => $delivery->request_id,
                    'food_id' => $delivery->request?->food_id,
                    'food_title' => $delivery->request?->food?->title,
                    'delivery_status' => $delivery->status,
                    'elapsed_minutes' => $elapsed,
                ]),
                dedupeKey: "stuck_delivery:{$delivery->id}:{$delivery->status}",
                eventType: 'delivery_stuck',
                subjectType: 'delivery',
                subjectId: $delivery->id,
                meta: ['status' => $delivery->status, 'elapsed_minutes' => $elapsed],
            );

            if ($sent > 0) {
                $alerted++;
            }
        }

        return $alerted;
    }
}
