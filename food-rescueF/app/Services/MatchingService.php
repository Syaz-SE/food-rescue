<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\MatchingRecommendation;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Notifications\DelayedRequestReminderNotification;
use App\Notifications\DeliveryAssignedNotification;
use App\Notifications\DonorRequestStatusNotification;
use App\Notifications\DualConfirmationConflictNotification;
use App\Notifications\RequestDecisionNotification;
use App\Notifications\UrgentAutoApprovedNotification;
use App\Support\DonationQuantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MatchingService
{
    public function __construct(
        private FoodAllocations $allocations,
        private BeneficiaryLimits $limits,
    ) {}

    /**
     * Compute and persist ranked intelligent matching recommendations for a food donation.
     * Stage 1 (Req 5.1): Mandatory filtering (valid unexpired food with available qty > 0, active verified beneficiaries within daily limit).
     * Stage 2 (Req 5.2): Weighted 100-point scoring (35% expiry, 30% need, 25% distance, 10% seniority & quantity fit).
     * Stage 3 (Req 5.3): Single eligible candidate bypasses ranking as is_only_candidate.
     */
    public function recommendForFood(Food $food, ?Carbon $at = null): Collection
    {
        $at ??= now();
        $food->loadMissing(['donorOrganization', 'category']);

        // Stage 1: Donation must be valid, open, unexpired, and have available quantity > 0.
        $isEligibleDonation = in_array($food->currentStatus($at), Food::OPEN, true)
            && $food->expirationCondition($at) !== 'expired'
            && ($food->remaining_quantity === null || (float) $food->remaining_quantity > 0);

        if (!$isEligibleDonation) {
            MatchingRecommendation::where('food_id', $food->id)
                ->where('status', 'suggested')
                ->delete();

            return collect();
        }

        $rejectedRequestIds = MatchingRecommendation::where('food_id', $food->id)
            ->where('status', 'rejected')
            ->whereNotNull('request_id')
            ->pluck('request_id')
            ->all();

        $pendingRequests = FoodRequest::with(['beneficiary.beneficiary', 'deliveries'])
            ->where('food_id', $food->id)
            ->where('status', 'pending')
            ->when(!empty($rejectedRequestIds), fn ($q) => $q->whereNotIn('id', $rejectedRequestIds))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Filter eligible pending requests (verified active beneficiary, within daily limit & available qty)
        $eligible = [];
        foreach ($pendingRequests as $req) {
            $user = $req->beneficiary;
            if (!$user || $user->is_deleted || $user->trashed() || $user->beneficiary?->blocksAccess()) {
                continue;
            }
            if ($food->remaining_quantity !== null && $req->requested_quantity !== null
                && (float) $req->requested_quantity > (float) $food->remaining_quantity) {
                continue;
            }
            if ($req->unit === 'meal' && $req->requested_quantity !== null) {
                $limitInfo = $this->limits->describe($user->beneficiary);
                if ($limitInfo['effective_limit'] !== null) {
                    $consumed = $this->limits->consumedToday($user->id, $at);
                    // consumedToday already includes this pending request if created today; reject only if total exceeds effective limit.
                    if ($consumed > (float) $limitInfo['effective_limit']) {
                        continue;
                    }
                }
            }
            $eligible[] = $req;
        }

        $earliestTs = !empty($eligible) ? min(array_map(fn ($r) => $r->created_at?->getTimestamp() ?? $at->getTimestamp(), $eligible)) : $at->getTimestamp();
        $latestTs = !empty($eligible) ? max(array_map(fn ($r) => $r->created_at?->getTimestamp() ?? $at->getTimestamp(), $eligible)) : $at->getTimestamp();

        $scored = [];
        foreach ($eligible as $req) {
            $scored[] = $this->scoreCandidate($food, $req, $at, $earliestTs, $latestTs);
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score'] ?: $a['request_id'] <=> $b['request_id']);

        $total = count($scored);
        $persisted = collect();

        DB::transaction(function () use ($food, $scored, $total, &$persisted) {
            $staleIds = MatchingRecommendation::where('food_id', $food->id)
                ->where('status', 'suggested')
                ->pluck('id');
            if ($staleIds->isNotEmpty()) {
                MatchingRecommendation::whereIn('id', $staleIds)->delete();
            }

            foreach ($scored as $idx => $entry) {
                $rank = $idx + 1;
                $rec = MatchingRecommendation::create([
                    'food_id' => $food->id,
                    'request_id' => $entry['request_id'],
                    'beneficiary_id' => $entry['beneficiary_id'],
                    'suggested_volunteer_id' => $entry['suggested_volunteer_id'],
                    'score' => $entry['score'],
                    'rank' => $rank,
                    'is_top_candidate' => $rank === 1,
                    'is_only_candidate' => $total === 1,
                    'reasons' => $entry['reasons'],
                    'status' => 'suggested',
                ]);
                $persisted->push($rec->load([
                    'beneficiary.beneficiary',
                    'request',
                    'suggestedVolunteer.volunteer',
                    'food.category',
                ]));
            }
        }, 3);

        return $persisted;
    }

    /**
     * Suggest ranked available volunteers for a delivery request (Req 5.1 & 5.4).
     * Filters by availability and max active tasks, then scores by workload, proximity, vehicle capacity, refrigeration, and rating.
     */
    public function suggestVolunteersForRequest(FoodRequest $request, ?int $excludeVolunteerId = null): array
    {
        $request->loadMissing(['food.donorOrganization', 'beneficiary.beneficiary']);
        $config = PlatformSetting::urgentMatchingConfig();
        $maxActiveTasks = $config['volunteer_max_active_tasks'];

        $declinedIds = Delivery::where('request_id', $request->id)
            ->where('status', 'declined')
            ->pluck('volunteer_id')
            ->all();
        if ($excludeVolunteerId !== null) {
            $declinedIds[] = $excludeVolunteerId;
        }

        $volunteers = User::where('role', 'volunteer')
            ->where('is_deleted', false)
            ->whereDoesntHave('volunteer', fn ($q) => $q->blocksAccess())
            ->when(!empty($declinedIds), fn ($q) => $q->whereNotIn('id', $declinedIds))
            ->with('volunteer')
            ->get()
            ->filter(fn (User $v) => ($v->volunteer?->availability_status ?? 'available') === 'available');

        $donorLat = $request->food?->pickup_latitude ?? $request->food?->donorOrganization?->latitude;
        $donorLng = $request->food?->pickup_longitude ?? $request->food?->donorOrganization?->longitude;
        $needsCold = $request->food?->storage_temp !== null && (float) $request->food->storage_temp <= 10.0;
        $requiredMeals = $request->requested_quantity !== null
            ? (DonationQuantity::mealEquivalent((float) $request->requested_quantity, $request->unit) ?? (float) $request->requested_quantity)
            : null;

        $activeCounts = Delivery::whereIn('status', Delivery::ACTIVE_STATUSES)
            ->selectRaw('volunteer_id, COUNT(*) as total')
            ->groupBy('volunteer_id')
            ->pluck('total', 'volunteer_id');

        $ranked = [];
        foreach ($volunteers as $vol) {
            $profile = $vol->volunteer;
            $activeCount = (int) ($activeCounts[$vol->id] ?? 0);
            // Mandatory Stage 1 filter (Req 5.1): volunteer must be within allowed active tasks limit.
            if ($activeCount >= $maxActiveTasks) {
                continue;
            }

            $score = 45.0;
            $reasons = [];

            // Workload score (up to 25 pts)
            $workloadPts = max(0, 25 - ($activeCount * 8));
            $score += $workloadPts;
            $reasons[] = $activeCount === 0 ? 'No active deliveries' : "{$activeCount} active assignment(s)";

            // Distance score (up to 15 pts)
            $distanceKm = null;
            if ($donorLat !== null && $donorLng !== null && $profile?->latitude !== null && $profile?->longitude !== null) {
                $distanceKm = $this->haversineKm((float) $donorLat, (float) $donorLng, (float) $profile->latitude, (float) $profile->longitude);
                $distPts = $distanceKm <= 3 ? 15 : ($distanceKm <= 10 ? 10 : ($distanceKm <= 25 ? 6 : 2));
                $score += $distPts;
                $reasons[] = round($distanceKm, 1) . ' km from pickup';
            } else {
                $score += 7;
            }

            // Vehicle capacity suitability (up to 10 pts, Req 5.4)
            $capacity = $profile?->vehicle_capacity;
            if ($requiredMeals !== null && $capacity !== null && $capacity > 0) {
                if ($capacity >= $requiredMeals) {
                    $score += 10;
                    $reasons[] = "Vehicle capacity ({$capacity} meals) fits order";
                } else {
                    $score += 2;
                    $reasons[] = "Limited vehicle capacity ({$capacity} meals)";
                }
            } elseif (!empty($profile?->vehicle_type)) {
                $score += 5;
            }

            // Refrigeration match (up to 10 pts)
            if ($needsCold && $profile?->has_refrigeration) {
                $score += 10;
                $reasons[] = 'Refrigerated transport available';
            }

            // Rating bonus (up to 5 pts)
            if ($profile?->rating_avg !== null) {
                $score += min(5, (float) $profile->rating_avg);
            }

            $ranked[] = [
                'volunteer_id' => $vol->id,
                'name' => $profile?->full_name ?? $vol->full_name,
                'phone' => $profile?->phone_number ?? $vol->phone,
                'vehicle_type' => $profile?->vehicle_type,
                'vehicle_capacity' => $capacity,
                'has_refrigeration' => (bool) ($profile?->has_refrigeration ?? false),
                'availability_status' => $profile?->availability_status ?? 'available',
                'active_assignments_count' => $activeCount,
                'distance_km' => $distanceKm !== null ? round($distanceKm, 2) : null,
                'score' => round($score, 2),
                'reasons' => $reasons,
            ];
        }

        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score'] ?: $a['active_assignments_count'] <=> $b['active_assignments_count']);

        return $ranked;
    }

    public function acceptRecommendation(int $recommendationId, ?User $admin, bool $autoApproved = false): array
    {
        $result = DB::transaction(function () use ($recommendationId, $admin, $autoApproved) {
            $rec = MatchingRecommendation::lockForUpdate()->findOrFail($recommendationId);
            abort_unless($rec->status === 'suggested', 409, 'This recommendation has already been decided.');
            $food = Food::with('restaurant')->lockForUpdate()->findOrFail($rec->food_id);
            $benefit = FoodRequest::with(['food.restaurant', 'beneficiary'])->lockForUpdate()->findOrFail($rec->request_id);
            abort_unless($benefit->status === 'pending', 409, 'This request is no longer pending.');

            $prevStatus = $benefit->status;
            $this->allocations->reserve($food, $benefit);
            $benefit->update([
                'approved_by' => $admin?->id,
                'approved_at' => now(),
                'auto_approved' => $autoApproved,
            ]);

            $rec->update([
                'status' => $autoApproved ? 'auto_approved' : 'accepted',
                'decided_by' => $admin?->id,
                'decided_at' => now(),
            ]);

            RequestAuditLogger::record(
                $benefit,
                $autoApproved ? 'auto_approved' : 'accepted',
                $prevStatus,
                'accepted',
                $autoApproved ? null : $admin,
                $autoApproved ? 'Urgent conditional auto-approval triggered by system.' : 'Approved via smart matching recommendation.',
                ['recommendation_id' => $rec->id, 'score' => (float) $rec->score],
                $autoApproved ? 'system' : null
            );

            $freshForNotif = $benefit->fresh('food.restaurant');
            if ($benefit->beneficiary) {
                $benefit->beneficiary->notify(new RequestDecisionNotification(
                    $freshForNotif,
                    $autoApproved ? 'auto_approved' : 'accepted'
                ));
            }
            // Notify donor that a request on their donation was approved (Section 1 Req 6.3).
            if ($food->restaurant) {
                $food->restaurant->notify(new DonorRequestStatusNotification(
                    $freshForNotif,
                    $autoApproved ? 'auto_approved' : 'accepted'
                ));
            }
            // Notify admins immediately when an urgent request is auto-approved (Section 1 Req 6.6 & Section 6 Req 5.9).
            if ($autoApproved) {
                User::where('role', 'admin')->where('is_deleted', false)
                    ->each(fn (User $adm) => $adm->notify(new UrgentAutoApprovedNotification($freshForNotif)));
            }

            $freshRequest = $benefit->fresh(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer']);
            if ($freshRequest->type === 'pickup') {
                app(HandoverOtpService::class)->issueForRequest($freshRequest);
            }

            return [
                'recommendation' => $rec->fresh(['beneficiary.beneficiary', 'request', 'suggestedVolunteer.volunteer']),
                'request' => $freshRequest,
                'food' => $food->fresh(),
            ];
        });

        // Requirement 5.10: Automatically re-run matching on remaining available quantity for partial distribution.
        $remainingRecs = collect();
        $food = $result['food'];
        if ($food && in_array($food->currentStatus(now()), Food::OPEN, true)
            && ($food->remaining_quantity === null || (float) $food->remaining_quantity > 0)) {
            $remainingRecs = $this->recommendForFood($food);
        }

        return [
            'recommendation' => $result['recommendation'],
            'request' => $result['request'],
            'remaining_recommendations' => $remainingRecs,
        ];
    }

    public function rejectRecommendation(int $recommendationId, string $reason, User $admin): array
    {
        $rejected = DB::transaction(function () use ($recommendationId, $reason, $admin) {
            $rec = MatchingRecommendation::lockForUpdate()->findOrFail($recommendationId);
            abort_unless($rec->status === 'suggested', 409, 'This recommendation has already been decided.');
            $benefit = FoodRequest::with(['food', 'beneficiary'])->lockForUpdate()->findOrFail($rec->request_id);

            $rec->update([
                'status' => 'rejected',
                'decision_reason' => $reason,
                'decided_by' => $admin->id,
                'decided_at' => now(),
            ]);

            if ($benefit->status === 'pending') {
                $prevStatus = $benefit->status;
                $benefit->update([
                    'status' => 'rejected',
                    'rejection_reason' => $reason,
                ]);
                RequestAuditLogger::record($benefit, 'rejected', $prevStatus, 'rejected', $admin, $reason, ['recommendation_id' => $rec->id]);
                if ($benefit->beneficiary) {
                    $benefit->beneficiary->notify(new RequestDecisionNotification($benefit->fresh('food'), 'rejected', $reason));
                }
            }

            return $rec->fresh();
        });

        // Automatically compute the next eligible candidate for this donation (Req 5.6).
        $food = Food::findOrFail($rejected->food_id);
        $remainingCandidates = $this->recommendForFood($food);

        return [
            'rejected' => $rejected,
            'next_candidate' => $remainingCandidates->first(),
            'remaining_candidates' => $remainingCandidates,
        ];
    }

    /**
     * Automatically approve urgent pending requests when conditional settings allow it (Req 5.9).
     */
    public function processUrgentAutoApprovals(?Carbon $now = null): array
    {
        $now ??= now();
        $config = PlatformSetting::urgentMatchingConfig();
        if (!$config['urgent_auto_approve_enabled']) {
            return ['enabled' => false, 'approved_count' => 0, 'approved_requests' => []];
        }

        $expiryCeiling = $now->copy()->addHours($config['urgent_expiry_threshold_hours']);
        $waitCutoff = $now->copy()->subMinutes($config['urgent_admin_wait_minutes']);

        $urgentFoods = Food::requestable($now)
            ->whereNotNull('expiry_datetime')
            ->where('expiry_datetime', '<=', $expiryCeiling)
            ->whereHas('requests', fn ($q) => $q->where('status', 'pending')->where('created_at', '<=', $waitCutoff))
            ->get();

        $approvedIds = [];
        foreach ($urgentFoods as $food) {
            $candidates = $this->recommendForFood($food, $now);
            foreach ($candidates as $rec) {
                if ($rec->request && $rec->request->status === 'pending' && $rec->request->created_at <= $waitCutoff) {
                    try {
                        $result = $this->acceptRecommendation($rec->id, null, autoApproved: true);
                        $approvedIds[] = $result['request']->id;
                        $food->refresh();
                        if (!in_array($food->currentStatus($now), Food::OPEN, true) || ($food->remaining_quantity !== null && (float) $food->remaining_quantity <= 0)) {
                            break;
                        }
                    } catch (\Throwable) {
                        continue;
                    }
                }
            }
        }

        return [
            'enabled' => true,
            'config' => $config,
            'approved_count' => count($approvedIds),
            'approved_requests' => $approvedIds,
        ];
    }

    /**
     * Section 6 Req 5.8: Escalating reminders to administrators for delayed normal (non-urgent) requests
     * WITHOUT auto-approving them.
     */
    public function processDelayedNormalRequestReminders(?Carbon $now = null): array
    {
        $now ??= now();
        $config = PlatformSetting::urgentMatchingConfig();
        $urgentCeiling = $now->copy()->addHours($config['urgent_expiry_threshold_hours']);
        $reminderInterval = $config['normal_request_reminder_minutes'];
        $cutoff = $now->copy()->subMinutes($reminderInterval);

        $admins = User::where('role', 'admin')->where('is_deleted', false)->get();
        if ($admins->isEmpty()) {
            return ['reminded_count' => 0, 'reminded_requests' => []];
        }

        $delayed = FoodRequest::with('food')
            ->where('status', 'pending')
            ->where('created_at', '<=', $cutoff)
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_admin_reminder_at')
                    ->orWhere('last_admin_reminder_at', '<=', $cutoff);
            })
            ->whereHas('food', function ($f) use ($now, $urgentCeiling) {
                $f->requestable($now)
                    ->where(function ($exp) use ($urgentCeiling) {
                        $exp->whereNull('expiry_datetime')
                            ->orWhere('expiry_datetime', '>', $urgentCeiling);
                    });
            })
            ->get();

        $remindedIds = [];
        foreach ($delayed as $req) {
            $nextLevel = ((int) $req->admin_reminder_count) + 1;
            $waitingMinutes = max(1, (int) $req->created_at->diffInMinutes($now));
            $req->update([
                'admin_reminder_count' => $nextLevel,
                'last_admin_reminder_at' => $now,
            ]);
            foreach ($admins as $admin) {
                $admin->notify(new DelayedRequestReminderNotification($req, $nextLevel, $waitingMinutes));
            }
            $remindedIds[] = $req->id;
        }

        return [
            'reminded_count' => count($remindedIds),
            'reminded_requests' => $remindedIds,
        ];
    }

    /**
     * Section 5 Req 3.2 & Section 6 Req 5.7 / 7.6:
     * Automatically expire overdue `awaiting_acceptance` volunteer assignments and notify admin with the next suggested volunteer.
     */
    public function processVolunteerAcceptanceTimeouts(?Carbon $now = null): array
    {
        $now ??= now();
        $admins = User::where('role', 'admin')->where('is_deleted', false)->get();

        $overdue = Delivery::with(['request.food', 'volunteer'])
            ->where('status', 'awaiting_acceptance')
            ->whereNotNull('acceptance_deadline_at')
            ->where('acceptance_deadline_at', '<=', $now)
            ->get();

        $expiredIds = [];
        foreach ($overdue as $item) {
            $result = DB::transaction(function () use ($item, $now) {
                $delivery = Delivery::lockForUpdate()->find($item->id);
                if (!$delivery || $delivery->status !== 'awaiting_acceptance') {
                    return null;
                }
                $benefit = FoodRequest::lockForUpdate()->find($delivery->request_id);
                $delivery->update([
                    'status' => 'declined',
                    'declined_at' => $now,
                    'decline_reason' => 'Acceptance deadline expired',
                ]);
                if ($benefit) {
                    if ($benefit->status === 'in_progress') {
                        $benefit->update(['status' => 'accepted']);
                    }
                    $benefit->handoverOtps()->whereNull('verified_at')->delete();
                    RequestAuditLogger::record(
                        $benefit,
                        'volunteer_timeout',
                        $benefit->status,
                        $benefit->status,
                        null,
                        'Volunteer acceptance deadline expired; task returned for reassignment.',
                        ['delivery_id' => $delivery->id, 'volunteer_id' => $delivery->volunteer_id],
                        'system'
                    );
                }

                return $delivery->fresh(['request.food', 'volunteer']);
            }, 3);

            if (!$result) {
                continue;
            }

            $expiredIds[] = $result->id;
            $nextVolunteers = $result->request ? $this->suggestVolunteersForRequest($result->request, $result->volunteer_id) : [];
            $nextName = $nextVolunteers[0]['name'] ?? null;

            $result->volunteer?->notify(new DeliveryAssignedNotification($result, 'timeout_volunteer', 'Acceptance deadline expired'));
            foreach ($admins as $admin) {
                $admin->notify(new DeliveryAssignedNotification($result, 'timeout', 'Acceptance deadline expired', $nextName));
            }
        }

        return [
            'expired_count' => count($expiredIds),
            'expired_deliveries' => $expiredIds,
        ];
    }

    /**
     * Section 6 Req 2.4 & Section 1 Req 6.6:
     * Detect one-sided handover confirmations past the timeout window, open conflict status, and alert admins immediately.
     */
    public function processDualConfirmationTimeouts(?Carbon $now = null): array
    {
        $now ??= now();
        $config = PlatformSetting::urgentMatchingConfig();
        $cutoff = $now->copy()->subMinutes($config['dual_confirmation_timeout_minutes']);
        $admins = User::where('role', 'admin')->where('is_deleted', false)->get();

        $candidates = FoodRequest::with(['food', 'delivery'])
            ->whereIn('status', FoodRequest::RESERVED)
            ->where(fn ($q) => $q->whereNull('conflict_status'))
            ->where(function ($q) use ($cutoff) {
                $q->where(function ($a) use ($cutoff) {
                    $a->where('type', 'delivery')
                        ->whereNotNull('donor_confirmed_at')
                        ->where('donor_confirmed_at', '<=', $cutoff)
                        ->whereNull('volunteer_confirmed_pickup_at');
                })->orWhere(function ($b) use ($cutoff) {
                    $b->where('type', 'delivery')
                        ->whereNotNull('volunteer_confirmed_delivery_at')
                        ->where('volunteer_confirmed_delivery_at', '<=', $cutoff)
                        ->whereNull('beneficiary_confirmed_at');
                })->orWhere(function ($c) use ($cutoff) {
                    $c->where('type', 'pickup')
                        ->whereNotNull('donor_confirmed_at')
                        ->where('donor_confirmed_at', '<=', $cutoff)
                        ->whereNull('beneficiary_confirmed_at');
                });
            })
            ->get();

        $flaggedIds = [];
        foreach ($candidates as $req) {
            $conflictType = $req->detectConflictType() ?? 'confirmation_timeout';
            $reason = "One-sided confirmation exceeded {$config['dual_confirmation_timeout_minutes']}-minute timeout.";
            $req->update([
                'conflict_status' => 'open',
                'conflict_resolution_reason' => $reason,
            ]);
            RequestAuditLogger::record(
                $req,
                'conflict_timeout_opened',
                $req->status,
                $req->status,
                null,
                $reason,
                ['conflict_type' => $conflictType],
                'system'
            );
            foreach ($admins as $admin) {
                $admin->notify(new DualConfirmationConflictNotification($req, $conflictType, $reason));
            }
            $flaggedIds[] = $req->id;
        }

        return [
            'flagged_count' => count($flaggedIds),
            'flagged_requests' => $flaggedIds,
        ];
    }

    private function scoreCandidate(Food $food, FoodRequest $req, Carbon $at, int $earliestTs, int $latestTs): array
    {
        $profile = $req->beneficiary?->beneficiary;
        $needLevel = $profile?->priority_level ?? 'normal';

        // 1. Expiration urgency (35% => 0-35 pts)
        $hoursLeft = $food->expiry_datetime ? max(0, $at->diffInMinutes($food->expiry_datetime, false) / 60) : null;
        $urgencyPts = match (true) {
            $hoursLeft === null => 8.0,
            $hoursLeft <= 6 => 35.0,
            $hoursLeft <= 12 => 26.0,
            $hoursLeft <= 24 => 18.0,
            default => 10.0,
        };

        // 2. Need level (30% => 0-30 pts)
        $needPts = match ($needLevel) {
            'high' => 30.0,
            'medium' => 21.0,
            'normal' => 12.0,
            default => 8.0,
        };
        if (in_array($profile?->beneficiary_type, ['association', 'organization'], true)) {
            $needPts = min(30.0, $needPts + 3.0);
        }

        // 3. Geographic distance (25% => 0-25 pts)
        $distanceKm = null;
        $donorLat = $food->pickup_latitude ?? $food->donorOrganization?->latitude;
        $donorLng = $food->pickup_longitude ?? $food->donorOrganization?->longitude;
        if ($donorLat !== null && $donorLng !== null && $profile?->latitude !== null && $profile?->longitude !== null) {
            $distanceKm = $this->haversineKm((float) $donorLat, (float) $donorLng, (float) $profile->latitude, (float) $profile->longitude);
            $distancePts = $distanceKm <= 3 ? 25.0 : ($distanceKm <= 10 ? 18.0 : ($distanceKm <= 25 ? 11.0 : 5.0));
        } else {
            $distancePts = 10.0;
        }

        // 4. Request seniority (up to 5 pts) & quantity fit (up to 5 pts) => 10% (0-10 pts)
        $fitPts = 3.0;
        if ($food->remaining_quantity !== null && $req->requested_quantity !== null && (float) $req->requested_quantity <= (float) $food->remaining_quantity) {
            $fitPts = 5.0;
        }
        $reqTs = $req->created_at?->getTimestamp() ?? $at->getTimestamp();
        $span = max(0, $latestTs - $earliestTs);
        $seniorityPts = $span > 0 ? round(5.0 * (1 - (($reqTs - $earliestTs) / $span)), 2) : 5.0;
        $qtySeniorityPts = round($fitPts + $seniorityPts, 2);

        $totalScore = round($urgencyPts + $needPts + $distancePts + $qtySeniorityPts, 2);

        $suggestedVolunteerId = null;
        $suggestedVolunteer = null;
        if ($req->type === 'delivery') {
            $volunteers = $this->suggestVolunteersForRequest($req);
            if (!empty($volunteers)) {
                $suggestedVolunteer = $volunteers[0];
                $suggestedVolunteerId = $suggestedVolunteer['volunteer_id'];
            }
        }

        $reasons = [
            'expiration_urgency' => [
                'points' => $urgencyPts,
                'weight_pct' => 35,
                'hours_until_expiry' => $hoursLeft !== null ? round($hoursLeft, 1) : null,
            ],
            'need_level' => [
                'points' => $needPts,
                'weight_pct' => 30,
                'level' => $needLevel,
                'beneficiary_type' => $req->beneficiary_type,
            ],
            'distance' => [
                'points' => $distancePts,
                'weight_pct' => 25,
                'distance_km' => $distanceKm !== null ? round($distanceKm, 2) : null,
            ],
            'quantity_and_seniority' => [
                'points' => $qtySeniorityPts,
                'weight_pct' => 10,
                'quantity_fit_points' => $fitPts,
                'seniority_points' => $seniorityPts,
                'requested_quantity' => $req->requested_quantity,
            ],
            'quantity_fit' => [
                'points' => $qtySeniorityPts,
                'requested_quantity' => $req->requested_quantity,
            ],
            'suggested_volunteer' => $suggestedVolunteer,
            'summary_en' => sprintf(
                'Expiry (+%s/35), Need: %s (+%s/30), Distance: %s (+%s/25), Seniority & fit (+%s/10)',
                $urgencyPts,
                $needLevel,
                $needPts,
                $distanceKm !== null ? round($distanceKm, 1) . ' km' : 'estimated',
                $distancePts,
                $qtySeniorityPts
            ),
            'summary_ar' => sprintf(
                'قرب الصلاحية (+%s/35)، مستوى الاحتياج: %s (+%s/30)، المسافة: %s (+%s/25)، الأقدمية وتوافق الكمية (+%s/10)',
                $urgencyPts,
                $needLevel,
                $needPts,
                $distanceKm !== null ? round($distanceKm, 1) . ' كم' : 'تقديرية',
                $distancePts,
                $qtySeniorityPts
            ),
        ];

        return [
            'request_id' => $req->id,
            'beneficiary_id' => $req->beneficiary_id,
            'suggested_volunteer_id' => $suggestedVolunteerId,
            'score' => $totalScore,
            'reasons' => $reasons,
        ];
    }

    private function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 2 * $earthRadius * asin(min(1.0, sqrt($a)));
    }
}
