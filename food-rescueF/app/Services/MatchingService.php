<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\MatchingRecommendation;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Notifications\AdminOperationalAlertNotification;
use App\Notifications\DelayedRequestReminderNotification;
use App\Notifications\RequestDecisionNotification;
use App\Notifications\RequestStatusNotification;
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
     */
    public function suggestVolunteersForRequest(FoodRequest $request, ?int $excludeVolunteerId = null): array
    {
        $request->loadMissing(['food.donorOrganization', 'beneficiary.beneficiary']);
        $maxActiveTasks = PlatformSetting::urgentMatchingConfig()['volunteer_max_active_tasks'];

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
            $food = Food::lockForUpdate()->findOrFail($rec->food_id);
            $benefit = FoodRequest::with(['food', 'beneficiary'])->lockForUpdate()->findOrFail($rec->request_id);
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

            return [
                'recommendation' => $rec->fresh(['beneficiary.beneficiary', 'request', 'suggestedVolunteer.volunteer']),
                'request' => $benefit->fresh(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer']),
                'food' => $food->fresh(),
            ];
        });

        $freshRequest = $result['request'];
        $decision = $autoApproved ? 'auto_approved' : 'accepted';
        $dispatcher = app(NotificationDispatcher::class);

        $dispatcher->send(
            $freshRequest->beneficiary,
            new RequestDecisionNotification($freshRequest, $decision),
            dedupeKey: "request_decision:{$freshRequest->id}:{$decision}",
            eventType: "request_{$decision}",
            subjectType: 'food_request',
            subjectId: $freshRequest->id,
        );

        // 6.3 #1 Notify donor when a beneficiary request is approved/auto-approved for their donation.
        $dispatcher->send(
            $freshRequest->food?->restaurant,
            new RequestStatusNotification($freshRequest, 'donor_request_approved', 'restaurant', extra: ['auto_approved' => $autoApproved]),
            dedupeKey: "donor_request_approved:{$freshRequest->id}",
            eventType: 'donor_request_approved',
            subjectType: 'food_request',
            subjectId: $freshRequest->id,
        );

        // 6.6 C Notify all administrators whenever a request is automatically approved.
        if ($autoApproved) {
            $config = PlatformSetting::urgentMatchingConfig();
            $dispatcher->sendToAdmins(
                new AdminOperationalAlertNotification('urgent_request_auto_approved', [
                    'request_id' => $freshRequest->id,
                    'food_id' => $freshRequest->food_id,
                    'food_title' => $freshRequest->food?->title,
                    'beneficiary_id' => $freshRequest->beneficiary_id,
                    'beneficiary_name' => $freshRequest->beneficiary?->beneficiary?->org_name ?? $freshRequest->beneficiary?->full_name,
                    'trigger_rule' => sprintf(
                        'expiry <= %dh & wait >= %dm',
                        $config['urgent_expiry_threshold_hours'],
                        $config['urgent_admin_wait_minutes']
                    ),
                    'approved_at' => optional($freshRequest->approved_at)->toIso8601String() ?? now()->toIso8601String(),
                ]),
                dedupeKey: "admin_auto_approved:{$freshRequest->id}",
                eventType: 'urgent_request_auto_approved',
                subjectType: 'food_request',
                subjectId: $freshRequest->id,
            );
        }

        if ($freshRequest->type === 'pickup') {
            app(HandoverOtpService::class)->issueForRequest($freshRequest);
        }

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
        [$rejected, $rejectedBenefit] = DB::transaction(function () use ($recommendationId, $reason, $admin) {
            $rec = MatchingRecommendation::lockForUpdate()->findOrFail($recommendationId);
            abort_unless($rec->status === 'suggested', 409, 'This recommendation has already been decided.');
            $benefit = FoodRequest::with(['food', 'beneficiary'])->lockForUpdate()->findOrFail($rec->request_id);

            $rec->update([
                'status' => 'rejected',
                'decision_reason' => $reason,
                'decided_by' => $admin->id,
                'decided_at' => now(),
            ]);

            $rejectedBenefit = null;
            if ($benefit->status === 'pending') {
                $prevStatus = $benefit->status;
                $benefit->update([
                    'status' => 'rejected',
                    'rejection_reason' => $reason,
                ]);
                RequestAuditLogger::record($benefit, 'rejected', $prevStatus, 'rejected', $admin, $reason, ['recommendation_id' => $rec->id]);
                $rejectedBenefit = $benefit->fresh(['food', 'beneficiary']);
            }

            return [$rec->fresh(), $rejectedBenefit];
        });

        if ($rejectedBenefit && $rejectedBenefit->beneficiary) {
            app(NotificationDispatcher::class)->send(
                $rejectedBenefit->beneficiary,
                new RequestDecisionNotification($rejectedBenefit, 'rejected', $reason),
                dedupeKey: "request_decision:{$rejectedBenefit->id}:rejected",
                eventType: 'request_rejected',
                subjectType: 'food_request',
                subjectId: $rejectedBenefit->id,
            );
        }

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

        $dispatcher = app(NotificationDispatcher::class);
        $remindedIds = [];
        foreach ($delayed as $req) {
            $nextLevel = ((int) $req->admin_reminder_count) + 1;
            $waitingMinutes = max(1, (int) $req->created_at->diffInMinutes($now));
            $req->update([
                'admin_reminder_count' => $nextLevel,
                'last_admin_reminder_at' => $now,
            ]);
            $dispatcher->sendToAdmins(
                new DelayedRequestReminderNotification($req, $nextLevel, $waitingMinutes),
                dedupeKey: "delayed_normal_reminder:{$req->id}:lvl{$nextLevel}",
                eventType: 'delayed_request_reminder',
                subjectType: 'food_request',
                subjectId: $req->id,
                meta: ['escalation_level' => $nextLevel, 'waiting_minutes' => $waitingMinutes],
            );
            $remindedIds[] = $req->id;
        }

        return [
            'reminded_count' => count($remindedIds),
            'reminded_requests' => $remindedIds,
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
