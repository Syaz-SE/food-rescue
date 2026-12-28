<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RequestResource;
use App\Models\Delivery;
use App\Models\DualConfirmationConflictLog;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Notifications\ConflictResolvedNotification;
use App\Notifications\RequestDecisionNotification;
use App\Notifications\RequestStatusNotification;
use App\Services\FoodAllocations;
use App\Services\HandoverOtpService;
use App\Services\MatchingService;
use App\Services\NotificationDispatcher;
use App\Services\RequestAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminMatchingController extends Controller
{
    public function forFood(int $foodId, MatchingService $matching)
    {
        $food = Food::with(['category', 'donorOrganization', 'restaurant'])->findOrFail($foodId);
        $recommendations = $matching->recommendForFood($food);

        return response()->json([
            'food_id' => $food->id,
            'food_title' => $food->title,
            'status' => $food->currentStatus(now()),
            'remaining_quantity' => $food->remaining_quantity,
            'recommendations' => $recommendations->map($this->formatRecommendation(...))->values(),
        ]);
    }

    public function forRequest(int $requestId, MatchingService $matching)
    {
        $benefit = FoodRequest::with('food')->findOrFail($requestId);
        $recommendations = $matching->recommendForFood($benefit->food);
        $match = $recommendations->firstWhere('request_id', $benefit->id);
        $volunteers = $benefit->type === 'delivery' ? $matching->suggestVolunteersForRequest($benefit) : [];

        return response()->json([
            'request_id' => $benefit->id,
            'food_id' => $benefit->food_id,
            'recommendation' => $match ? $this->formatRecommendation($match) : null,
            'all_candidates' => $recommendations->map($this->formatRecommendation(...))->values(),
            'suggested_volunteers' => $volunteers,
        ]);
    }

    public function acceptRecommendation(Request $request, int $recommendationId, MatchingService $matching)
    {
        $result = $matching->acceptRecommendation($recommendationId, $request->user());

        return response()->json([
            'recommendation' => $this->formatRecommendation($result['recommendation']),
            'request' => new RequestResource($result['request']),
            'remaining_recommendations' => ($result['remaining_recommendations'] ?? collect())->map($this->formatRecommendation(...))->values(),
        ]);
    }

    public function rejectRecommendation(Request $request, int $recommendationId, MatchingService $matching)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $result = $matching->rejectRecommendation($recommendationId, $data['reason'], $request->user());

        return response()->json([
            'rejected_id' => $result['rejected']->id,
            'next_candidate' => $result['next_candidate'] ? $this->formatRecommendation($result['next_candidate']) : null,
            'remaining_candidates' => $result['remaining_candidates']->map($this->formatRecommendation(...))->values(),
        ]);
    }

    public function acceptRequest(Request $request, int $id, FoodAllocations $allocations, HandoverOtpService $otpService, MatchingService $matching)
    {
        $foodId = FoodRequest::findOrFail($id)->food_id;
        $benefit = DB::transaction(function () use ($foodId, $id, $request, $allocations) {
            // Always lock foods before requests to prevent AB-BA InnoDB deadlocks with donor/beneficiary endpoints.
            $food = Food::lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::with(['food', 'beneficiary'])->lockForUpdate()->findOrFail($id);
            abort_unless($benefit->status === 'pending', 409, 'Only pending requests can be accepted.');

            $prevStatus = $benefit->status;
            $allocations->reserve($food, $benefit);
            $benefit->update([
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'auto_approved' => false,
            ]);
            RequestAuditLogger::record($benefit, 'accepted', $prevStatus, 'accepted', $request->user(), 'Request accepted by administrator.');

            return $benefit->fresh(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer']);
        }, 3);

        $dispatcher = app(NotificationDispatcher::class);
        $dispatcher->send(
            $benefit->beneficiary,
            new RequestDecisionNotification($benefit, 'accepted'),
            dedupeKey: "request_decision:{$benefit->id}:accepted",
            eventType: 'request_accepted',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );
        // 6.3 #1 Notify donor that a beneficiary request was approved for their donation.
        $dispatcher->send(
            $benefit->food?->restaurant,
            new RequestStatusNotification($benefit, 'donor_request_approved', 'restaurant', extra: ['auto_approved' => false]),
            dedupeKey: "donor_request_approved:{$benefit->id}",
            eventType: 'donor_request_approved',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        if ($benefit->type === 'pickup') {
            $otpService->issueForRequest($benefit);
        }
        $freshFood = $benefit->food?->fresh();
        if ($freshFood && in_array($freshFood->currentStatus(now()), Food::OPEN, true)
            && ($freshFood->remaining_quantity === null || (float) $freshFood->remaining_quantity > 0)) {
            $matching->recommendForFood($freshFood);
        }

        return new RequestResource($benefit);
    }

    public function rejectRequest(Request $request, int $id, MatchingService $matching)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $benefit = DB::transaction(function () use ($id, $data, $request) {
            $benefit = FoodRequest::with(['food', 'beneficiary'])->lockForUpdate()->findOrFail($id);
            abort_unless($benefit->status === 'pending', 409, 'Only pending requests can be rejected.');
            $prevStatus = $benefit->status;
            $benefit->update([
                'status' => 'rejected',
                'rejection_reason' => $data['reason'],
            ]);
            RequestAuditLogger::record($benefit, 'rejected', $prevStatus, 'rejected', $request->user(), $data['reason']);

            return $benefit->fresh(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer']);
        });

        app(NotificationDispatcher::class)->send(
            $benefit->beneficiary,
            new RequestDecisionNotification($benefit, 'rejected', $data['reason']),
            dedupeKey: "request_decision:{$benefit->id}:rejected",
            eventType: 'request_rejected',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        $next = $matching->recommendForFood($benefit->food)->first();

        return response()->json([
            'request' => new RequestResource($benefit),
            'next_candidate' => $next ? $this->formatRecommendation($next) : null,
        ]);
    }

    public function getUrgentSettings()
    {
        return response()->json(PlatformSetting::urgentMatchingConfig());
    }

    public function updateUrgentSettings(Request $request)
    {
        $data = $request->validate([
            'urgent_auto_approve_enabled' => ['required', 'boolean'],
            'urgent_expiry_threshold_hours' => ['required', 'integer', 'between:1,72'],
            'urgent_admin_wait_minutes' => ['required', 'integer', 'between:5,1440'],
            'volunteer_acceptance_deadline_minutes' => ['sometimes', 'integer', 'between:5,180'],
            'dual_confirmation_timeout_minutes' => ['sometimes', 'integer', 'between:5,1440'],
            'normal_request_reminder_minutes' => ['sometimes', 'integer', 'between:10,1440'],
            'volunteer_max_active_tasks' => ['sometimes', 'integer', 'between:1,20'],
        ]);

        $actorId = $request->user()->id;
        PlatformSetting::setValue('urgent_auto_approve_enabled', $data['urgent_auto_approve_enabled'] ? '1' : '0', $actorId);
        PlatformSetting::setValue('urgent_expiry_threshold_hours', (string) $data['urgent_expiry_threshold_hours'], $actorId);
        PlatformSetting::setValue('urgent_admin_wait_minutes', (string) $data['urgent_admin_wait_minutes'], $actorId);
        foreach ([
            'volunteer_acceptance_deadline_minutes',
            'dual_confirmation_timeout_minutes',
            'normal_request_reminder_minutes',
            'volunteer_max_active_tasks',
        ] as $optKey) {
            if (array_key_exists($optKey, $data)) {
                PlatformSetting::setValue($optKey, (string) $data[$optKey], $actorId);
            }
        }

        return response()->json(PlatformSetting::urgentMatchingConfig());
    }

    public function runUrgentAutoApproval(MatchingService $matching)
    {
        return response()->json($matching->processUrgentAutoApprovals());
    }

    public function runNormalRequestReminders(MatchingService $matching)
    {
        return response()->json($matching->processDelayedNormalRequestReminders());
    }

    public function conflicts(Request $request)
    {
        $statusFilter = $request->query('status');
        $requests = FoodRequest::with([
            'food.restaurant',
            'food.category',
            'beneficiary.beneficiary',
            'delivery.volunteer',
            'conflictLogs.admin',
        ])
            ->where(function ($q) {
                $q->whereIn('conflict_status', ['open', 'resolved'])
                    ->orWhere(function ($m) {
                        $m->whereNotNull('volunteer_confirmed_delivery_at')
                            ->whereNull('beneficiary_confirmed_at')
                            ->where('status', '!=', 'completed');
                    })
                    ->orWhere(function ($m) {
                        $m->whereNotNull('donor_confirmed_at')
                            ->whereNull('volunteer_confirmed_pickup_at')
                            ->where('type', 'delivery');
                    });
            })
            ->latest('updated_at')
            ->get()
            ->filter(function (FoodRequest $r) use ($statusFilter) {
                $effective = $r->conflict_status ?? ($r->detectConflictType() ? 'open' : null);
                if (!$effective) {
                    return false;
                }
                if ($statusFilter && $effective !== $statusFilter) {
                    return false;
                }

                return true;
            })
            ->values();

        return response()->json([
            'data' => $requests->map(fn (FoodRequest $r) => (new RequestResource($r))->resolve() + [
                'conflict_logs' => $r->conflictLogs->map(fn ($log) => [
                    'id' => $log->id,
                    'conflict_type' => $log->conflict_type,
                    'previous_status' => $log->previous_status,
                    'resolved_status' => $log->resolved_status,
                    'reason' => $log->reason,
                    'admin_name' => $log->admin?->full_name,
                    'created_at' => $log->created_at?->toIso8601String(),
                ])->values(),
            ]),
        ]);
    }

    public function resolveConflict(Request $request, int $id, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'resolved_status' => ['required', Rule::in(['completed', 'in_progress', 'accepted', 'cancelled'])],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $foodId = FoodRequest::findOrFail($id)->food_id;
        $resolved = DB::transaction(function () use ($foodId, $id, $data, $request, $allocations) {
            // Always lock foods before requests to prevent AB-BA InnoDB deadlocks.
            $food = Food::lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::with(['food.restaurant', 'beneficiary', 'delivery.volunteer'])
                ->lockForUpdate()
                ->findOrFail($id);

            $previousStatus = $benefit->status;
            $conflictType = $benefit->detectConflictType() ?? 'manual_conflict';

            abort_if(
                in_array($previousStatus, ['completed', 'cancelled', 'rejected'], true) && $data['resolved_status'] !== $previousStatus,
                409,
                'Cannot transition an already finalized request to a different status.'
            );

            if ($data['resolved_status'] === 'completed' && $benefit->status !== 'completed') {
                if (in_array($benefit->status, FoodRequest::RESERVED, true)) {
                    $allocations->receive($food, $benefit, null, true);
                } else {
                    $benefit->update(['status' => 'completed']);
                }
                if ($benefit->delivery && $benefit->delivery->status !== 'delivered') {
                    $benefit->delivery->update(['status' => 'delivered', 'delivered_at' => now()]);
                }
            } elseif ($data['resolved_status'] === 'cancelled' && $benefit->status !== 'cancelled') {
                $allocations->cancel($food, $benefit);
            } else {
                $benefit->update(['status' => $data['resolved_status']]);
            }

            $benefit->update([
                'conflict_status' => 'resolved',
                'conflict_resolution_reason' => $data['reason'],
                'conflict_resolved_by' => $request->user()->id,
                'conflict_resolved_at' => now(),
            ]);

            DualConfirmationConflictLog::create([
                'request_id' => $benefit->id,
                'conflict_type' => $conflictType,
                'previous_status' => $previousStatus,
                'resolved_status' => $data['resolved_status'],
                'reason' => $data['reason'],
                'admin_id' => $request->user()->id,
                'created_at' => now(),
            ]);
            RequestAuditLogger::record($benefit, 'conflict_resolved', $previousStatus, $data['resolved_status'], $request->user(), $data['reason'], ['conflict_type' => $conflictType]);

            return $benefit->fresh(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer', 'conflictLogs.admin']);
        }, 3);

        $dispatcher = app(NotificationDispatcher::class);
        foreach ([
            ['user' => $resolved->beneficiary, 'role' => 'beneficiary'],
            ['user' => $resolved->food?->restaurant, 'role' => 'restaurant'],
            ['user' => $resolved->delivery?->volunteer, 'role' => 'volunteer'],
        ] as $target) {
            $dispatcher->send(
                $target['user'],
                new ConflictResolvedNotification($resolved, $data['resolved_status'], $data['reason'], $target['role']),
            );
        }

        return response()->json([
            'request' => new RequestResource($resolved),
            'conflict_logs' => $resolved->conflictLogs,
        ]);
    }

    private function formatRecommendation($rec): array
    {
        return [
            'id' => $rec->id,
            'food_id' => $rec->food_id,
            'request_id' => $rec->request_id,
            'beneficiary_id' => $rec->beneficiary_id,
            'beneficiary_name' => $rec->beneficiary?->beneficiary?->org_name ?? $rec->beneficiary?->full_name,
            'beneficiary_type' => $rec->request?->beneficiary_type ?? $rec->beneficiary?->beneficiary?->beneficiary_type ?? 'individual',
            'need_level' => $rec->beneficiary?->beneficiary?->priority_level ?? 'normal',
            'requested_quantity' => $rec->request?->requested_quantity,
            'unit' => $rec->request?->unit,
            'collection_method' => $rec->request?->type,
            'score' => (float) $rec->score,
            'rank' => (int) $rec->rank,
            'is_top_candidate' => (bool) $rec->is_top_candidate,
            'is_only_candidate' => (bool) $rec->is_only_candidate,
            'reasons' => $rec->reasons,
            'suggested_volunteer_id' => $rec->suggested_volunteer_id,
            'suggested_volunteer_name' => $rec->suggestedVolunteer?->volunteer?->full_name ?? $rec->suggestedVolunteer?->full_name,
            'status' => $rec->status,
            'decision_reason' => $rec->decision_reason,
            'decided_at' => $rec->decided_at?->toIso8601String(),
        ];
    }
}
