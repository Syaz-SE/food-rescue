<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Http\Resources\RequestResource;
use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
use App\Notifications\AdminOperationalAlertNotification;
use App\Notifications\DeliveryAssignedNotification;
use App\Notifications\DeliveryStageNotification;
use App\Notifications\RequestStatusNotification;
use App\Services\FoodAllocations;
use App\Services\HandoverOtpService;
use App\Services\MatchingService;
use App\Services\NotificationDispatcher;
use App\Services\RequestAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeliveryController extends Controller
{
    private const RELATIONS = ['request.food.restaurant', 'request.food.donorOrganization', 'request.beneficiary.beneficiary', 'volunteer'];

    public function available(Request $request)
    {
        $query = FoodRequest::with(['food.restaurant', 'beneficiary'])
            ->where('type', 'delivery')
            ->where('status', 'accepted')
            ->whereHas('food', fn ($food) => $food->unexpired(now()))
            ->whereDoesntHave('deliveries', fn ($d) => $d->whereIn('status', Delivery::ACTIVE_STATUSES));

        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $term = '%'.strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($w) use ($term) {
                $w->whereHas('food', fn ($f) => $f->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(location) LIKE ? ESCAPE '!'", [$term]))
                    ->orWhereRaw("LOWER(COALESCE(delivery_address, '')) LIKE ? ESCAPE '!'", [$term]);
            });
        }

        return RequestResource::collection($query->latest()->get());
    }

    public function mine(Request $request)
    {
        $query = Delivery::with(self::RELATIONS)->where('volunteer_id', $request->user()->id);

        if ($status = $request->query('status')) {
            if (in_array($status, Delivery::STATUSES, true)) {
                $query->where('status', $status);
            }
        }
        if ($request->boolean('history')) {
            $query->whereIn('status', ['delivered', 'declined', 'cancelled']);
        }
        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $term = '%'.strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereHas('request', function ($r) use ($term) {
                $r->whereRaw("LOWER(COALESCE(delivery_address, '')) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('food', fn ($f) => $f->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])
                        ->orWhereRaw("LOWER(location) LIKE ? ESCAPE '!'", [$term]))
                    ->orWhereHas('beneficiary', fn ($b) => $b->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term]));
            });
        }

        return DeliveryResource::collection($query->latest()->get());
    }

    public function accept(Request $request, int $requestId, HandoverOtpService $otpService)
    {
        $foodId = FoodRequest::findOrFail($requestId)->food_id;
        $delivery = DB::transaction(function () use ($request, $requestId, $foodId) {
            $food = Food::with('donorOrganization')->lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::with('beneficiary.beneficiary')->lockForUpdate()->findOrFail($requestId);
            abort_unless($benefit->type === 'delivery' && $benefit->status === 'accepted'
                && $food->expirationCondition(now()) !== 'expired', 400, 'Not ready for delivery');
            abort_if($benefit->deliveries()->whereIn('status', Delivery::ACTIVE_STATUSES)->exists(), 400, 'Already assigned');

            $prevStatus = $benefit->status;
            $delivery = $benefit->deliveries()->create([
                'volunteer_id' => $request->user()->id,
                'status' => 'on_the_way',
                'accepted_at' => now(),
                'pickup_address' => $food->location ?? $food->donorOrganization?->address,
                'pickup_latitude' => $food->pickup_latitude ?? $food->donorOrganization?->latitude,
                'pickup_longitude' => $food->pickup_longitude ?? $food->donorOrganization?->longitude,
                'delivery_address' => $benefit->delivery_address ?? $benefit->beneficiary?->beneficiary?->address,
                'delivery_latitude' => $benefit->delivery_latitude ?? $benefit->beneficiary?->beneficiary?->latitude,
                'delivery_longitude' => $benefit->delivery_longitude ?? $benefit->beneficiary?->beneficiary?->longitude,
            ]);
            $benefit->update(['status' => 'in_progress']);
            RequestAuditLogger::record($benefit, 'volunteer_accepted', $prevStatus, 'in_progress', $request->user(), 'Volunteer claimed available delivery task.', ['delivery_id' => $delivery->id]);

            return $delivery;
        }, 3);

        $delivery->load(self::RELATIONS);
        $req = $delivery->request;
        $dispatcher = app(NotificationDispatcher::class);
        $dispatcher->send(
            $req?->food?->restaurant,
            new RequestStatusNotification($req, 'donor_volunteer_assigned', 'restaurant', extra: [
                'delivery_id' => $delivery->id,
                'volunteer_name' => $delivery->volunteer?->full_name,
            ]),
            dedupeKey: "delivery_assigned:{$delivery->id}:restaurant",
            eventType: 'donor_volunteer_assigned',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );
        $dispatcher->send(
            $req?->beneficiary,
            new DeliveryStageNotification($req, 'volunteer_accepted', 'beneficiary', $delivery),
            dedupeKey: "delivery_accepted:{$delivery->id}:beneficiary",
            eventType: 'delivery_volunteer_accepted',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );
        $dispatcher->sendToAdmins(
            new DeliveryAssignedNotification($delivery, 'accepted'),
            dedupeKey: "delivery_accepted:{$delivery->id}:admin",
            eventType: 'delivery_accepted',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );

        $otpService->issueForRequest($req->fresh());

        return new DeliveryResource($delivery);
    }

    public function acceptAssignment(Request $request, int $deliveryId, HandoverOtpService $otpService)
    {
        $initial = Delivery::with('request')->findOrFail($deliveryId);
        $delivery = DB::transaction(function () use ($request, $initial) {
            $food = Food::lockForUpdate()->findOrFail($initial->request->food_id);
            $benefit = FoodRequest::lockForUpdate()->findOrFail($initial->request_id);
            $delivery = Delivery::lockForUpdate()->findOrFail($initial->id);
            abort_unless($delivery->volunteer_id === $request->user()->id, 403, 'Not your delivery');
            abort_unless($delivery->status === 'awaiting_acceptance', 409, 'This assignment is not awaiting acceptance.');
            abort_if($delivery->acceptance_deadline_at && $delivery->acceptance_deadline_at->isPast(), 409, 'The acceptance deadline for this delivery has expired.');
            abort_unless($food->expirationCondition(now()) !== 'expired', 409, 'This donation has expired.');

            $prevStatus = $benefit->status;
            $delivery->update([
                'status' => 'on_the_way',
                'accepted_at' => now(),
            ]);
            $benefit->update(['status' => 'in_progress']);
            RequestAuditLogger::record($benefit, 'volunteer_accepted', $prevStatus, 'in_progress', $request->user(), 'Volunteer accepted assigned delivery.', ['delivery_id' => $delivery->id]);

            return $delivery;
        }, 3);

        $delivery->load(self::RELATIONS);
        $req = $delivery->request;
        $dispatcher = app(NotificationDispatcher::class);
        $dispatcher->sendToAdmins(
            new DeliveryAssignedNotification($delivery, 'accepted'),
            dedupeKey: "delivery_accepted:{$delivery->id}:admin",
            eventType: 'delivery_accepted',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );
        $dispatcher->send(
            $req?->food?->restaurant,
            new DeliveryStageNotification($req, 'volunteer_accepted', 'restaurant', $delivery),
            dedupeKey: "delivery_accepted:{$delivery->id}:restaurant",
            eventType: 'delivery_volunteer_accepted',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );
        $dispatcher->send(
            $req?->beneficiary,
            new DeliveryStageNotification($req, 'volunteer_accepted', 'beneficiary', $delivery),
            dedupeKey: "delivery_accepted:{$delivery->id}:beneficiary",
            eventType: 'delivery_volunteer_accepted',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );

        $otpService->issueForRequest($req->fresh());

        return new DeliveryResource($delivery);
    }

    public function declineAssignment(Request $request, int $deliveryId, MatchingService $matching)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $initial = Delivery::with('request')->findOrFail($deliveryId);
        $delivery = DB::transaction(function () use ($request, $initial, $data) {
            $benefit = FoodRequest::lockForUpdate()->findOrFail($initial->request_id);
            $delivery = Delivery::lockForUpdate()->findOrFail($initial->id);
            abort_unless($delivery->volunteer_id === $request->user()->id, 403, 'Not your delivery');
            abort_unless(in_array($delivery->status, ['awaiting_acceptance', 'on_the_way'], true), 409, 'Cannot decline after pickup.');

            $prevStatus = $benefit->status;
            $delivery->update([
                'status' => 'declined',
                'declined_at' => now(),
                'decline_reason' => $data['reason'],
            ]);
            if ($benefit->status === 'in_progress') {
                $benefit->update(['status' => 'accepted']);
            }
            $benefit->handoverOtps()->whereNull('verified_at')->delete();
            RequestAuditLogger::record($benefit, 'volunteer_declined', $prevStatus, $benefit->status, $request->user(), $data['reason'], ['delivery_id' => $delivery->id]);

            return $delivery;
        }, 3);

        $delivery->load(self::RELATIONS);
        $nextVolunteers = $delivery->request ? $matching->suggestVolunteersForRequest($delivery->request, $request->user()->id) : [];
        $nextVolunteer = $nextVolunteers[0] ?? null;

        app(NotificationDispatcher::class)->sendToAdmins(
            new DeliveryAssignedNotification($delivery, 'declined', $data['reason']),
            dedupeKey: "delivery_declined:{$delivery->id}:admin",
            eventType: 'delivery_declined',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );

        return response()->json(
            (new DeliveryResource($delivery))->resolve($request)
            + ['next_suggested_volunteer' => $nextVolunteer]
        );
    }

    public function updateStatus(Request $request, int $deliveryId, FoodAllocations $allocations, HandoverOtpService $otpService)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['on_the_way', 'picked_up', 'in_delivery', 'delivered'])],
            'received_quantity' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
            'final' => ['sometimes', 'boolean'],
            'await_beneficiary_confirmation' => ['sometimes', 'boolean'],
        ]);
        $initial = Delivery::with('request')->findOrFail($deliveryId);
        $statusChanged = false;
        $awaitedBeneficiary = false;
        $delivery = DB::transaction(function () use ($request, $initial, $data, $allocations, &$statusChanged, &$awaitedBeneficiary) {
            $food = Food::lockForUpdate()->findOrFail($initial->request->food_id);
            $benefit = FoodRequest::lockForUpdate()->findOrFail($initial->request_id);
            $delivery = Delivery::lockForUpdate()->findOrFail($initial->id);
            abort_unless($delivery->volunteer_id === $request->user()->id, 403, 'Not your delivery');

            $next = $data['status'];
            $received = isset($data['received_quantity']) ? (float) $data['received_quantity'] : null;
            if ($delivery->status === $next && ($next !== 'delivered' || $received === null || $received === (float) $benefit->received_quantity)) {
                return $delivery;
            }
            abort_unless($food->expirationCondition(now()) !== 'expired' && $benefit->status === 'in_progress', 409, 'This delivery is closed or expired.');

            $validTransition = ($delivery->status === 'on_the_way' && $next === 'picked_up')
                || ($delivery->status === 'picked_up' && in_array($next, ['in_delivery', 'delivered'], true))
                || ($delivery->status === 'in_delivery' && $next === 'delivered');
            abort_unless($validTransition, 409, 'Invalid delivery transition.');

            if ($next === 'picked_up') {
                $allocations->recordCollection($food, $benefit);
                $updates = ['volunteer_confirmed_pickup_at' => now()];
                if ($benefit->conflict_status === 'open' && $benefit->donor_confirmed_at !== null) {
                    $updates['conflict_status'] = null;
                }
                $benefit->update($updates);
                $delivery->update(['status' => 'picked_up', 'picked_up_at' => now()]);
                RequestAuditLogger::record($benefit, 'picked_up', $benefit->status, $benefit->status, $request->user(), 'Volunteer marked food picked up from donor.', ['delivery_id' => $delivery->id]);
                $statusChanged = true;

                return $delivery;
            }

            if ($next === 'in_delivery') {
                $delivery->update(['status' => 'in_delivery']);
                RequestAuditLogger::record($benefit, 'in_delivery', $benefit->status, $benefit->status, $request->user(), 'Volunteer marked delivery as in transit.', ['delivery_id' => $delivery->id]);
                $statusChanged = true;

                return $delivery;
            }

            // $next === 'delivered'
            $benefit->update(['volunteer_confirmed_delivery_at' => now()]);
            if ($request->boolean('await_beneficiary_confirmation')) {
                $benefit->update(['conflict_status' => 'open']);
                $delivery->update(['status' => 'delivered', 'delivered_at' => now()]);
                RequestAuditLogger::record($benefit, 'conflict_opened', $benefit->status, $benefit->status, $request->user(), 'Volunteer confirmed delivery awaiting beneficiary confirmation.', ['delivery_id' => $delivery->id]);
                $statusChanged = true;
                $awaitedBeneficiary = true;

                return $delivery;
            }

            $prevStatus = $benefit->status;
            $allocations->receive($food, $benefit, $received, $request->boolean('final'));
            if ($benefit->status !== 'completed') {
                return $delivery;
            }
            $delivery->update(['status' => 'delivered', 'delivered_at' => now()]);
            RequestAuditLogger::record($benefit, 'delivered', $prevStatus, 'completed', $request->user(), 'Volunteer completed food delivery.', ['delivery_id' => $delivery->id]);
            $statusChanged = true;

            return $delivery;
        }, 3);

        $delivery->load(self::RELATIONS);
        $req = $delivery->request;
        $dispatcher = app(NotificationDispatcher::class);

        if ($statusChanged && $req) {
            if ($delivery->status === 'picked_up') {
                foreach ([
                    ['user' => $req->food?->restaurant, 'role' => 'restaurant'],
                    ['user' => $req->beneficiary, 'role' => 'beneficiary'],
                    ['user' => $delivery->volunteer, 'role' => 'volunteer'],
                ] as $target) {
                    $dispatcher->send(
                        $target['user'],
                        new DeliveryStageNotification($req, 'picked_up', $target['role'], $delivery),
                        dedupeKey: "delivery_stage:{$req->id}:picked_up:{$target['role']}",
                        eventType: 'delivery_picked_up',
                        subjectType: 'food_request',
                        subjectId: $req->id,
                    );
                }
            } elseif ($delivery->status === 'in_delivery') {
                foreach ([
                    ['user' => $req->beneficiary, 'role' => 'beneficiary'],
                    ['user' => $req->food?->restaurant, 'role' => 'restaurant'],
                ] as $target) {
                    $dispatcher->send(
                        $target['user'],
                        new DeliveryStageNotification($req, 'in_delivery', $target['role'], $delivery),
                        dedupeKey: "delivery_stage:{$req->id}:in_delivery:{$target['role']}",
                        eventType: 'delivery_in_progress',
                        subjectType: 'food_request',
                        subjectId: $req->id,
                    );
                }
            } elseif ($delivery->status === 'delivered' && $awaitedBeneficiary) {
                $dispatcher->send(
                    $req->beneficiary,
                    new DeliveryStageNotification($req, 'delivery_ready', 'beneficiary', $delivery),
                    dedupeKey: "delivery_stage:{$req->id}:delivery_ready:beneficiary",
                    eventType: 'delivery_ready',
                    subjectType: 'food_request',
                    subjectId: $req->id,
                );
                $dispatcher->sendToAdmins(
                    new AdminOperationalAlertNotification('dual_confirmation_conflict', [
                        'request_id' => $req->id,
                        'food_id' => $req->food_id,
                        'food_title' => $req->food?->title,
                        'conflict_type' => 'volunteer_without_beneficiary',
                        'reported_by_role' => 'volunteer',
                    ]),
                    dedupeKey: "conflict_open:{$req->id}:volunteer_without_beneficiary",
                    eventType: 'dual_confirmation_conflict',
                    subjectType: 'food_request',
                    subjectId: $req->id,
                );
            } elseif ($delivery->status === 'delivered' && $req->status === 'completed') {
                foreach ([
                    ['user' => $req->food?->restaurant, 'role' => 'restaurant'],
                    ['user' => $req->beneficiary, 'role' => 'beneficiary'],
                    ['user' => $delivery->volunteer, 'role' => 'volunteer'],
                ] as $target) {
                    $dispatcher->send(
                        $target['user'],
                        new DeliveryStageNotification($req, 'completed', $target['role'], $delivery),
                        dedupeKey: "delivery_stage:{$req->id}:completed:{$target['role']}",
                        eventType: 'delivery_completed',
                        subjectType: 'food_request',
                        subjectId: $req->id,
                    );
                }
            }
        }

        if (in_array($delivery->status, ['picked_up', 'in_delivery'], true)) {
            $otpService->issueDeliveryReceiptOtp($req->fresh());
        }

        return new DeliveryResource($delivery);
    }

    /**
     * Requirement 5.3.5 & 6.2.1: Volunteer verifies the donor's 6-digit pickup OTP to confirm food pickup from donor.
     */
    public function confirmPickupOtp(Request $request, int $deliveryId, HandoverOtpService $otpService, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'otp' => ['required', 'string', 'size:6', 'regex:/\A[0-9]{6}\z/'],
        ]);

        $result = $otpService->verifyPickupByVolunteer($deliveryId, $data['otp'], $request->user(), $allocations);
        if ($result['errors'] !== null) {
            $firstMessage = collect($result['errors'])->flatten()->first() ?? 'Invalid donor pickup OTP.';
            return response()->json([
                'message' => $firstMessage,
                'errors' => $result['errors'],
            ], 422);
        }

        return new DeliveryResource($result['delivery']);
    }

    /**
     * Requirement 3.7 (Scenario A): Volunteer verifies the beneficiary's 6-digit delivery-receipt OTP
     * to atomically confirm final delivery and complete the request.
     */
    public function confirmDeliveryOtp(Request $request, int $deliveryId, HandoverOtpService $otpService, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'otp' => ['required', 'string', 'size:6', 'regex:/\A[0-9]{6}\z/'],
        ]);

        $result = $otpService->verifyDeliveryByVolunteer($deliveryId, $data['otp'], $request->user(), $allocations);
        if ($result['errors'] !== null) {
            $firstMessage = collect($result['errors'])->flatten()->first() ?? 'Invalid delivery receipt OTP.';
            return response()->json([
                'message' => $firstMessage,
                'errors' => $result['errors'],
            ], 422);
        }

        return new DeliveryResource($result['delivery']);
    }
}
