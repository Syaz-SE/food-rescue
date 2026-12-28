<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DonorRequestResource;
use App\Http\Resources\RequestResource;
use App\Models\Beneficiary;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
use App\Notifications\AdminOperationalAlertNotification;
use App\Notifications\DeliveryStageNotification;
use App\Notifications\RequestCancelledNotification;
use App\Notifications\RequestDecisionNotification;
use App\Notifications\RequestStatusNotification;
use App\Services\BeneficiaryLimits;
use App\Services\FoodAllocations;
use App\Services\HandoverOtpService;
use App\Services\NotificationDispatcher;
use App\Services\RequestAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RequestController extends Controller
{
    private const RELATIONS = ['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer', 'rating'];

    public function store(Request $request, BeneficiaryLimits $limits, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'food_id' => ['required', 'exists:foods,id'],
            'type' => ['required', Rule::in(['pickup', 'delivery'])],
            'notes' => ['nullable', 'string', 'max:1024'],
            'delivery_address' => ['nullable', 'string', 'max:1024'],
            'delivery_latitude' => ['nullable', 'numeric', 'between:-90,90', 'decimal:0,6'],
            'delivery_longitude' => ['nullable', 'numeric', 'between:-180,180', 'decimal:0,6'],
            'requested_quantity' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
            'expected_collection_time' => ['nullable', 'date', 'after:now'],
        ]);
        if ($data['type'] === 'delivery' && empty(trim((string) ($data['delivery_address'] ?? '')))) {
            return response()->json(['detail' => 'Delivery address required for delivery'], 400);
        }
        if ((isset($data['delivery_latitude']) && !isset($data['delivery_longitude']))
            || (!isset($data['delivery_latitude']) && isset($data['delivery_longitude']))) {
            throw ValidationException::withMessages([
                'delivery_latitude' => 'Both delivery latitude and longitude must be provided together.',
            ]);
        }

        $benefit = DB::transaction(function () use ($data, $request, $limits, $allocations) {
            // All requests and limit changes for this beneficiary serialize on the same user row.
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $food = Food::lockForUpdate()->findOrFail($data['food_id']);
            $profile = $user->beneficiary()->first();
            abort_if($user->is_deleted || $profile?->blocksAccess(), 403);
            $at = now();
            $quantity = isset($data['requested_quantity']) ? (float) $data['requested_quantity'] : null;
            if ($food->original_quantity === null && $quantity !== null) {
                throw ValidationException::withMessages(['requested_quantity' => 'This listing is requested as a whole.']);
            }
            $quantity ??= $food->remaining_quantity === null ? null : (float) $food->remaining_quantity;
            $allocations->ensureAvailable($food, $quantity);
            abort_if($quantity !== null && $quantity <= 0, 400, 'Food is not available.');
            if ($food->unit === 'meal') {
                if (floor($quantity) !== $quantity) {
                    throw ValidationException::withMessages(['requested_quantity' => 'Enter a whole number of meals.']);
                }
                $limits->check($user->id, $profile, (int) $quantity, $at);
            }

            // Keep one active request per beneficiary and one active request per whole, unmeasured donation.
            $active = $food->requests()->whereIn('status', ['pending', ...FoodRequest::RESERVED]);
            if ($quantity !== null) {
                $active->where('beneficiary_id', $user->id);
            }
            abort_if($active->exists(), 400, 'This food already has an active request for this beneficiary or is requested as a whole.');

            $expectedCollection = isset($data['expected_collection_time'])
                ? Carbon::parse($data['expected_collection_time'])->utc()
                : ($food->expiry_datetime && $food->expiry_datetime->isFuture()
                    ? now()->addHours(2)->min($food->expiry_datetime->copy()->subMinutes(15)->max(now()->addMinutes(15)))
                    : now()->addHours(2));
            if (isset($data['expected_collection_time']) && $food->expiry_datetime && $expectedCollection->gt($food->expiry_datetime)) {
                throw ValidationException::withMessages([
                    'expected_collection_time' => 'Expected collection time must be on or before the donation expiration time.',
                ]);
            }

            $deliveryLat = $data['type'] === 'delivery'
                ? ($data['delivery_latitude'] ?? $profile?->latitude)
                : null;
            $deliveryLng = $data['type'] === 'delivery'
                ? ($data['delivery_longitude'] ?? $profile?->longitude)
                : null;

            $created = $food->requests()->create([
                'beneficiary_id' => $user->id,
                'beneficiary_type' => $profile?->beneficiary_type ?? Beneficiary::INDIVIDUAL,
                'type' => $data['type'],
                'notes' => $data['notes'] ?? null,
                'delivery_address' => $data['type'] === 'delivery' ? trim((string) $data['delivery_address']) : null,
                'delivery_latitude' => $deliveryLat,
                'delivery_longitude' => $deliveryLng,
                'expected_collection_time' => $expectedCollection,
                'status' => 'pending',
                'requested_quantity' => $quantity,
                'unit' => $food->unit,
            ]);
            RequestAuditLogger::record($created, 'created', null, 'pending', $user, 'Beneficiary submitted benefit request.');

            return $created;
        }, 3);

        $benefit->load(self::RELATIONS);
        app(NotificationDispatcher::class)->send(
            $benefit->beneficiary,
            new RequestStatusNotification($benefit, 'under_review', 'beneficiary'),
            dedupeKey: "request_under_review:{$benefit->id}",
            eventType: 'request_under_review',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        return new RequestResource($benefit);
    }

    public function mine(Request $request, BeneficiaryLimits $limits)
    {
        $query = FoodRequest::with(self::RELATIONS)->where('beneficiary_id', $request->user()->id);
        if ($status = $request->query('status')) {
            if (in_array($status, FoodRequest::STATUSES, true)) {
                $query->where('status', $status);
            }
        }
        if ($type = $request->query('type')) {
            if (in_array($type, ['pickup', 'delivery'], true)) {
                $query->where('type', $type);
            }
        }
        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $term = '%'.strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($w) use ($term) {
                $w->whereHas('food', fn ($f) => $f->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(location) LIKE ? ESCAPE '!'", [$term]))
                    ->orWhereRaw("LOWER(COALESCE(delivery_address, '')) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(COALESCE(notes, '')) LIKE ? ESCAPE '!'", [$term]);
            });
        }

        if ($request->boolean('paginate') || $request->has('page')) {
            $perPage = min(50, max(1, (int) $request->query('per_page', 10)));
            $paginator = $query->latest()->paginate($perPage);
            $user = $request->user();

            return response()->json([
                'data' => RequestResource::collection($paginator->getCollection())->resolve($request),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'daily_benefit_summary' => $limits->summary($user->id, $user->beneficiary()->first()),
            ]);
        }

        return RequestResource::collection($query->latest()->get());
    }

    public function forRestaurant(Request $request)
    {
        $query = FoodRequest::with(['food.restaurant', 'food.category', 'delivery.volunteer'])
            ->whereHas('food', fn ($food) => $food->where('user_id', $request->user()->id));

        if ($foodId = $request->query('food_id')) {
            $query->where('food_id', (int) $foodId);
        }
        if ($status = $request->query('status')) {
            if (in_array($status, FoodRequest::STATUSES, true)) {
                $query->where('status', $status);
            }
        }
        if ($type = $request->query('type')) {
            if (in_array($type, ['pickup', 'delivery'], true)) {
                $query->where('type', $type);
            }
        }
        if (($q = trim((string) $request->query('q', ''))) !== '') {
            // Privacy (Req 3.1): Donors may search by food title or request ID, never by beneficiary personal info.
            $term = '%'.strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($w) use ($term, $q) {
                $w->whereHas('food', fn ($f) => $f->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term]));
                if (ctype_digit($q)) {
                    $w->orWhereKey((int) $q);
                }
            });
        }

        return DonorRequestResource::collection($query->latest()->get());
    }

    public function accept(Request $request, int $id, FoodAllocations $allocations, HandoverOtpService $otpService)
    {
        $benefit = $this->changeModel($id, function (Food $food, FoodRequest $benefit) use ($request, $allocations) {
            abort_unless($food->user_id === $request->user()->id, 403, 'Not your listing');
            abort_unless($benefit->status === 'pending', 400, 'Request already handled');
            $prevStatus = $benefit->status;
            $allocations->reserve($food, $benefit);
            $benefit->update(['approved_by' => $request->user()->id, 'approved_at' => now()]);
            RequestAuditLogger::record($benefit, 'accepted', $prevStatus, 'accepted', $request->user(), 'Donor accepted benefit request.');
        });

        $benefit->load(['food.restaurant', 'food.category', 'beneficiary', 'delivery.volunteer']);
        app(NotificationDispatcher::class)->send(
            $benefit->beneficiary,
            new RequestDecisionNotification($benefit, 'accepted'),
            dedupeKey: "request_decision:{$benefit->id}:accepted",
            eventType: 'request_accepted',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        if ($benefit->type === 'pickup') {
            $otpService->issueForRequest($benefit);
        }

        return new DonorRequestResource($benefit);
    }

    public function reject(Request $request, int $id)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        $benefit = $this->changeModel($id, function (Food $food, FoodRequest $benefit) use ($request, $data) {
            abort_unless($food->user_id === $request->user()->id, 403, 'Not your listing');
            abort_unless($benefit->status === 'pending', 400, 'Request already handled');
            $prevStatus = $benefit->status;
            $benefit->update(['status' => 'rejected', 'rejection_reason' => $data['reason'] ?? null]);
            RequestAuditLogger::record($benefit, 'rejected', $prevStatus, 'rejected', $request->user(), $data['reason'] ?? null);
        });

        $benefit->load(['food.restaurant', 'food.category', 'beneficiary', 'delivery.volunteer']);
        app(NotificationDispatcher::class)->send(
            $benefit->beneficiary,
            new RequestDecisionNotification($benefit, 'rejected', $data['reason'] ?? null),
            dedupeKey: "request_decision:{$benefit->id}:rejected",
            eventType: 'request_rejected',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        return new DonorRequestResource($benefit);
    }

    public function handoverOtp(Request $request, int $id, HandoverOtpService $otpService)
    {
        $benefit = FoodRequest::with(['food', 'delivery'])->findOrFail($id);

        return response()->json(
            $otpService->revealForRecipient($benefit, $request->user()),
            headers: ['Cache-Control' => 'private, no-store']
        );
    }

    public function donorPickupOtp(Request $request, int $id, HandoverOtpService $otpService)
    {
        $benefit = FoodRequest::with(['food', 'delivery'])->findOrFail($id);

        return response()->json(
            $otpService->revealDonorPickupOtp($benefit, $request->user()),
            headers: ['Cache-Control' => 'private, no-store']
        );
    }

    public function history(Request $request, int $id)
    {
        $benefit = FoodRequest::with(['food', 'deliveries', 'statusHistories.actor'])->findOrFail($id);
        $user = $request->user();
        $isAllowed = $user->role === 'admin'
            || ($user->role === 'restaurant' && $benefit->food?->user_id === $user->id)
            || ($user->role === 'beneficiary' && $benefit->beneficiary_id === $user->id)
            || ($user->role === 'volunteer' && $benefit->deliveries->contains('volunteer_id', $user->id));
        abort_unless($isAllowed, 403, 'You are not authorized to view this request history.');

        return response()->json([
            'request_id' => $benefit->id,
            'history' => $benefit->statusHistories->map(fn ($h) => [
                'id' => $h->id,
                'event_type' => $h->event_type,
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'actor_id' => $h->actor_id,
                'actor_role' => $h->actor_role,
                'actor_name' => $h->actor?->full_name,
                'notes' => $h->notes,
                'metadata' => $h->metadata,
                'created_at' => $h->created_at?->toIso8601String(),
            ])->values(),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function confirmHandoverOtp(Request $request, int $id, HandoverOtpService $otpService, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'otp' => ['required', 'string', 'size:6', 'regex:/\A[0-9]{6}\z/'],
        ]);

        $result = $otpService->verifyByDonor($id, $data['otp'], $request->user(), $allocations);
        if ($result['errors'] !== null) {
            // Return 422 response directly (instead of throwing) so EnsureDonorIsActive's outer DB::transaction commits the attempt counter.
            $firstMessage = collect($result['errors'])->flatten()->first() ?? 'Invalid handover OTP.';
            return response()->json([
                'message' => $firstMessage,
                'errors' => $result['errors'],
            ], 422);
        }

        return new DonorRequestResource($result['request']);
    }

    public function cancel(Request $request, int $id, FoodAllocations $allocations)
    {
        $wasReserved = false;
        $activeVolunteer = null;
        $actorRole = $request->user()->role;

        $benefit = $this->changeModel($id, function (Food $food, FoodRequest $benefit) use ($request, $allocations, &$wasReserved, &$activeVolunteer) {
            $user = $request->user();
            abort_unless(($user->role === 'restaurant' && $food->user_id === $user->id)
                || ($user->role === 'beneficiary' && $benefit->beneficiary_id === $user->id), 403);
            abort_unless(in_array($benefit->status, ['pending', ...FoodRequest::RESERVED], true), 409, 'This request cannot be cancelled.');
            abort_if($benefit->handover_verified_at !== null, 409, 'This request cannot be cancelled after verified handover.');
            if ($user->role === 'beneficiary') {
                abort_if($benefit->donor_confirmed_at !== null, 409, 'This request cannot be cancelled after donor handover confirmation.');
            }
            abort_if(in_array($benefit->delivery?->status, ['picked_up', 'in_delivery', 'delivered'], true), 409, 'Confirm delivery before closing a picked-up or delivered request.');

            $wasReserved = in_array($benefit->status, FoodRequest::RESERVED, true);
            $activeVolunteer = $benefit->delivery && in_array($benefit->delivery->status, \App\Models\Delivery::ACTIVE_STATUSES, true)
                ? $benefit->delivery->volunteer
                : null;

            $allocations->cancel($food, $benefit);
        });

        $benefit->load(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer', 'rating']);
        $dispatcher = app(NotificationDispatcher::class);

        // Beneficiary is notified on any request cancellation (Requirement 6.2).
        $dispatcher->send(
            $benefit->beneficiary,
            new RequestCancelledNotification($benefit, $actorRole, 'beneficiary'),
            dedupeKey: "request_cancelled:{$benefit->id}:beneficiary",
            eventType: 'request_cancelled',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        if ($wasReserved) {
            if ($actorRole === 'beneficiary') {
                $dispatcher->send(
                    $benefit->food?->restaurant,
                    new RequestCancelledNotification($benefit, 'beneficiary', 'restaurant'),
                    dedupeKey: "request_cancelled:{$benefit->id}:restaurant",
                    eventType: 'request_cancelled',
                    subjectType: 'food_request',
                    subjectId: $benefit->id,
                );
            }
            if ($activeVolunteer) {
                $dispatcher->send(
                    $activeVolunteer,
                    new RequestCancelledNotification($benefit, $actorRole, 'volunteer'),
                    dedupeKey: "request_cancelled:{$benefit->id}:volunteer",
                    eventType: 'request_cancelled',
                    subjectType: 'food_request',
                    subjectId: $benefit->id,
                );
            }
        }

        if ($actorRole === 'restaurant') {
            return new DonorRequestResource($benefit);
        }

        return new RequestResource($benefit);
    }

    public function donorConfirmHandoff(Request $request, int $id)
    {
        $conflictOpened = false;
        $benefit = $this->changeModel($id, function (Food $food, FoodRequest $benefit) use ($request, &$conflictOpened) {
            abort_unless($food->user_id === $request->user()->id, 403, 'Not your listing');
            abort_unless(in_array($benefit->status, FoodRequest::RESERVED, true), 409, 'Only reserved requests can confirm handoff.');
            $updates = [
                'donor_confirmed_at' => now(),
                'donor_confirmed_by' => $request->user()->id,
            ];
            if ($benefit->type === 'delivery' && $benefit->volunteer_confirmed_pickup_at === null) {
                $updates['conflict_status'] = 'open';
                $conflictOpened = true;
            } elseif ($benefit->conflict_status === 'open' && $benefit->volunteer_confirmed_pickup_at !== null) {
                $updates['conflict_status'] = null;
            }
            $benefit->update($updates);
        });

        $benefit->load(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer', 'rating']);
        if ($conflictOpened) {
            app(NotificationDispatcher::class)->sendToAdmins(
                new AdminOperationalAlertNotification('dual_confirmation_conflict', [
                    'request_id' => $benefit->id,
                    'food_id' => $benefit->food_id,
                    'food_title' => $benefit->food?->title,
                    'conflict_type' => 'donor_without_volunteer',
                    'reported_by_role' => 'restaurant',
                ]),
                dedupeKey: "conflict_open:{$benefit->id}:donor_without_volunteer",
                eventType: 'dual_confirmation_conflict',
                subjectType: 'food_request',
                subjectId: $benefit->id,
            );
        }

        return new DonorRequestResource($benefit);
    }

    public function reportConflict(Request $request, int $id)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        $benefit = $this->changeModel($id, function (Food $food, FoodRequest $benefit) use ($request, $data) {
            $user = $request->user();
            $involved = $food->user_id === $user->id
                || $benefit->beneficiary_id === $user->id
                || $benefit->delivery?->volunteer_id === $user->id;
            abort_unless($involved, 403);
            $benefit->update([
                'conflict_status' => 'open',
                'conflict_resolution_reason' => $data['reason'] ?? $benefit->conflict_resolution_reason,
            ]);
        });

        $benefit->load(self::RELATIONS);
        app(NotificationDispatcher::class)->sendToAdmins(
            new AdminOperationalAlertNotification('dual_confirmation_conflict', [
                'request_id' => $benefit->id,
                'food_id' => $benefit->food_id,
                'food_title' => $benefit->food?->title,
                'conflict_type' => $benefit->detectConflictType() ?? 'manual_conflict',
                'reported_by_role' => $request->user()->role,
                'reason' => $data['reason'] ?? null,
            ]),
            dedupeKey: "conflict_reported:{$benefit->id}:{$request->user()->id}:".now()->format('YmdHi'),
            eventType: 'dual_confirmation_conflict',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        if ($request->user()?->role === 'restaurant') {
            return new DonorRequestResource($benefit);
        }

        return new RequestResource($benefit);
    }

    public function receive(Request $request, int $id, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'received_quantity' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
            'final' => ['sometimes', 'boolean'],
        ]);

        $wasCompleted = false;
        $benefit = $this->changeModel($id, function (Food $food, FoodRequest $benefit) use ($request, $data, $allocations, &$wasCompleted) {
            abort_unless($benefit->beneficiary_id === $request->user()->id, 403);
            $canConfirmDelivery = $benefit->type === 'delivery'
                && $benefit->status === 'in_progress'
                && $benefit->volunteer_confirmed_delivery_at !== null;
            abort_unless($benefit->type === 'pickup' || $canConfirmDelivery, 409, 'The assigned volunteer confirms delivery.');
            $received = isset($data['received_quantity']) ? (float) $data['received_quantity'] : null;
            $wasCompleted = $benefit->status === 'completed';
            if ($wasCompleted && ($received === null || $received === (float) $benefit->received_quantity)) {
                return;
            }
            $allocations->receive($food, $benefit, $received, $request->boolean('final'));
        });

        $benefit->load(self::RELATIONS);
        if (!$wasCompleted && $benefit->status === 'completed') {
            $dispatcher = app(NotificationDispatcher::class);
            $stage = $benefit->type === 'pickup' ? 'self_pickup_completed' : 'completed';
            $targets = [
                ['user' => $benefit->food?->restaurant, 'role' => 'restaurant'],
                ['user' => $benefit->beneficiary, 'role' => 'beneficiary'],
            ];
            if ($benefit->type === 'delivery' && $benefit->delivery?->volunteer) {
                $targets[] = ['user' => $benefit->delivery->volunteer, 'role' => 'volunteer'];
            }
            foreach ($targets as $target) {
                $dispatcher->send(
                    $target['user'],
                    new DeliveryStageNotification($benefit, $stage, $target['role'], $benefit->delivery),
                    dedupeKey: "delivery_stage:{$benefit->id}:completed:{$target['role']}",
                    eventType: $stage,
                    subjectType: 'food_request',
                    subjectId: $benefit->id,
                );
            }
        }

        return new RequestResource($benefit);
    }

    private function changeModel(int $id, callable $apply): FoodRequest
    {
        $foodId = FoodRequest::findOrFail($id)->food_id;

        return DB::transaction(function () use ($foodId, $id, $apply) {
            $food = Food::lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::lockForUpdate()->findOrFail($id);
            $apply($food, $benefit);

            return $benefit;
        }, 3);
    }

    private function change(Request $request, int $id, callable $apply)
    {
        $benefit = $this->changeModel($id, $apply);
        if ($request->user()?->role === 'restaurant') {
            return new DonorRequestResource($benefit->load(['food.restaurant', 'food.category', 'delivery.volunteer']));
        }

        $benefit->load(self::RELATIONS);
        app(NotificationDispatcher::class)->send(
            $benefit->beneficiary,
            new RequestStatusNotification($benefit, 'under_review', 'beneficiary'),
            dedupeKey: "request_under_review:{$benefit->id}",
            eventType: 'request_under_review',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        return new RequestResource($benefit);
    }
}
