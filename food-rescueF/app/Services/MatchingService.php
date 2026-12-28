<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\MatchingRecommendation;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Notifications\AdminOperationalAlertNotification;
use App\Notifications\RequestDecisionNotification;
use App\Notifications\RequestStatusNotification;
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
     */
    public function recommendForFood(Food $food, ?Carbon $at = null): Collection
    {
        $at ??= now();
        $food->loadMissing(['donorOrganization', 'category']);

        $rejectedRequestIds = MatchingRecommendation::where('food_id', $food->id)
            ->where('status', 'rejected')
            ->whereNotNull('request_id')
            ->pluck('request_id')
            ->all();

        $pendingRequests = FoodRequest::with(['beneficiary.beneficiary', 'deliveries'])
            ->where('food_id', $food->id)
            ->where('status', 'pending')
            ->when(!empty($rejectedRequestIds), fn ($q) => $q->whereNotIn('id', $rejectedRequestIds))
            ->get();

        $scored = [];
        foreach ($pendingRequests as $req) {
            $user = $req->beneficiary;
            if (!$user || $user->is_deleted || $user->trashed() || $user->beneficiary?->blocksAccess()) {
                continue;
            }
            $scored[] = $this->scoreCandidate($food, $req, $at);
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
     * Suggest ranked available volunteers for a delivery request.
     */
    public function suggestVolunteersForRequest(FoodRequest $request, ?int $excludeVolunteerId = null): array
    {
        $request->loadMissing(['food.donorOrganization', 'beneficiary.beneficiary']);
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

        $activeCounts = Delivery::whereIn('status', Delivery::ACTIVE_STATUSES)
            ->selectRaw('volunteer_id, COUNT(*) as total')
            ->groupBy('volunteer_id')
            ->pluck('total', 'volunteer_id');

        $ranked = [];
        foreach ($volunteers as $vol) {
            $profile = $vol->volunteer;
            $activeCount = (int) ($activeCounts[$vol->id] ?? 0);
            $score = 50.0;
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

            return [
                'recommendation' => $rec->fresh(['beneficiary.beneficiary', 'request', 'suggestedVolunteer.volunteer']),
                'request' => $benefit->fresh(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer']),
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

        return $result;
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
                $benefit->update([
                    'status' => 'rejected',
                    'rejection_reason' => $reason,
                ]);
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
     * Automatically approve urgent pending requests when conditional settings allow it (Req 5.7).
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

    private function scoreCandidate(Food $food, FoodRequest $req, Carbon $at): array
    {
        $profile = $req->beneficiary?->beneficiary;
        $needLevel = $profile?->priority_level ?? 'normal';

        // 1. Expiration urgency (0-35 pts)
        $hoursLeft = $food->expiry_datetime ? max(0, $at->diffInMinutes($food->expiry_datetime, false) / 60) : null;
        $urgencyPts = match (true) {
            $hoursLeft === null => 8.0,
            $hoursLeft <= 6 => 35.0,
            $hoursLeft <= 12 => 25.0,
            $hoursLeft <= 24 => 18.0,
            default => 10.0,
        };

        // 2. Need level (0-35 pts)
        $needPts = match ($needLevel) {
            'high' => 35.0,
            'medium' => 25.0,
            'normal' => 15.0,
            default => 8.0,
        };
        if (in_array($profile?->beneficiary_type, ['association', 'organization'], true)) {
            $needPts = min(35.0, $needPts + 4.0);
        }

        // 3. Distance (0-20 pts)
        $distanceKm = null;
        $donorLat = $food->pickup_latitude ?? $food->donorOrganization?->latitude;
        $donorLng = $food->pickup_longitude ?? $food->donorOrganization?->longitude;
        if ($donorLat !== null && $donorLng !== null && $profile?->latitude !== null && $profile?->longitude !== null) {
            $distanceKm = $this->haversineKm((float) $donorLat, (float) $donorLng, (float) $profile->latitude, (float) $profile->longitude);
            $distancePts = $distanceKm <= 3 ? 20.0 : ($distanceKm <= 10 ? 14.0 : ($distanceKm <= 25 ? 8.0 : 4.0));
        } else {
            $distancePts = 8.0;
        }

        // 4. Quantity fit & daily headroom (0-10 pts)
        $qtyPts = 6.0;
        if ($food->remaining_quantity !== null && $req->requested_quantity !== null && (float) $req->requested_quantity <= (float) $food->remaining_quantity) {
            $qtyPts = 10.0;
        }

        $totalScore = round($urgencyPts + $needPts + $distancePts + $qtyPts, 2);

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
                'hours_until_expiry' => $hoursLeft !== null ? round($hoursLeft, 1) : null,
            ],
            'need_level' => [
                'points' => $needPts,
                'level' => $needLevel,
                'beneficiary_type' => $req->beneficiary_type,
            ],
            'distance' => [
                'points' => $distancePts,
                'distance_km' => $distanceKm !== null ? round($distanceKm, 2) : null,
            ],
            'quantity_fit' => [
                'points' => $qtyPts,
                'requested_quantity' => $req->requested_quantity,
            ],
            'suggested_volunteer' => $suggestedVolunteer,
            'summary_en' => sprintf(
                'Need: %s (+%s), Expiry urgency (+%s), Distance: %s (+%s)',
                $needLevel,
                $needPts,
                $urgencyPts,
                $distanceKm !== null ? round($distanceKm, 1) . ' km' : 'estimated',
                $distancePts
            ),
            'summary_ar' => sprintf(
                'مستوى الاحتياج: %s (+%s)، أولوية الصلاحية (+%s)، المسافة: %s (+%s)',
                $needLevel,
                $needPts,
                $urgencyPts,
                $distanceKm !== null ? round($distanceKm, 1) . ' كم' : 'تقديرية',
                $distancePts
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
