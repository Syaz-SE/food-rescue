<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Http\Resources\RequestResource;
use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
<<<<<<< Updated upstream
use App\Services\FoodAllocations;
=======
use App\Models\User;
use App\Notifications\DeliveryAssignedNotification;
use App\Notifications\DeliveryStageNotification;
use App\Notifications\DualConfirmationConflictNotification;
use App\Services\FoodAllocations;
use App\Services\HandoverOtpService;
use App\Services\MatchingService;
use App\Services\RequestAuditLogger;
>>>>>>> Stashed changes
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeliveryController extends Controller
{
    private const RELATIONS = ['request.food.restaurant', 'request.food.donorOrganization', 'request.beneficiary.beneficiary', 'volunteer'];

    public function available()
    {
<<<<<<< Updated upstream
        $items = FoodRequest::with(['food.restaurant', 'beneficiary'])
            ->where('type', 'delivery')->where('status', 'accepted')
=======
        $query = FoodRequest::with(['food.restaurant', 'food.donorOrganization', 'beneficiary.beneficiary'])
            ->where('type', 'delivery')
            ->where('status', 'accepted')
>>>>>>> Stashed changes
            ->whereHas('food', fn ($food) => $food->unexpired(now()))
            ->whereDoesntHave('delivery')->latest()->get();

        return RequestResource::collection($items);
    }

    public function mine(Request $request)
    {
<<<<<<< Updated upstream
        return DeliveryResource::collection(Delivery::with(self::RELATIONS)->where('volunteer_id', $request->user()->id)->latest()->get());
=======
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
>>>>>>> Stashed changes
    }

    public function accept(Request $request, int $requestId)
    {
        $foodId = FoodRequest::findOrFail($requestId)->food_id;
        $delivery = DB::transaction(function () use ($request, $requestId, $foodId) {
            $food = Food::with('donorOrganization')->lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::with('beneficiary.beneficiary')->lockForUpdate()->findOrFail($requestId);
            abort_unless($benefit->type === 'delivery' && $benefit->status === 'accepted'
                && $food->expirationCondition(now()) !== 'expired', 400, 'Not ready for delivery');
            abort_if($benefit->delivery()->exists(), 400, 'Already assigned');

<<<<<<< Updated upstream
            $delivery = $benefit->delivery()->create(['volunteer_id' => $request->user()->id, 'status' => 'on_the_way']);
=======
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
>>>>>>> Stashed changes
            $benefit->update(['status' => 'in_progress']);
            RequestAuditLogger::record($benefit, 'volunteer_accepted', $prevStatus, 'in_progress', $request->user(), 'Volunteer claimed available delivery task.', ['delivery_id' => $delivery->id]);

            return $delivery;
        }, 3);

<<<<<<< Updated upstream
        return new DeliveryResource($delivery->load(self::RELATIONS));
    }

    public function updateStatus(Request $request, int $deliveryId, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['on_the_way', 'picked_up', 'delivered'])],
=======
        $freshReq = $delivery->request->fresh();
        $otpService->issueForRequest($freshReq);
        $otpService->issueDonorPickupOtp($freshReq);

        return new DeliveryResource($delivery->load(self::RELATIONS));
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

            User::where('role', 'admin')->where('is_deleted', false)
                ->each(fn (User $admin) => $admin->notify(new DeliveryAssignedNotification($delivery->fresh('request.food'), 'accepted')));

            return $delivery;
        }, 3);

        $freshReq = $delivery->request->fresh();
        $otpService->issueForRequest($freshReq);
        $otpService->issueDonorPickupOtp($freshReq);

        return new DeliveryResource($delivery->load(self::RELATIONS));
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

        $freshRequest = $delivery->request->fresh(['food.donorOrganization', 'beneficiary.beneficiary']);
        $nextVolunteers = $freshRequest ? $matching->suggestVolunteersForRequest($freshRequest, $request->user()->id) : [];
        $nextVolunteer = $nextVolunteers[0] ?? null;

        User::where('role', 'admin')->where('is_deleted', false)
            ->each(fn (User $admin) => $admin->notify(new DeliveryAssignedNotification(
                $delivery->fresh('request.food'),
                'declined',
                $data['reason'],
                $nextVolunteer['name'] ?? null
            )));

        return response()->json(
            (new DeliveryResource($delivery->load(self::RELATIONS)))->resolve($request)
            + ['next_suggested_volunteer' => $nextVolunteer]
        );
    }

    public function updateStatus(Request $request, int $deliveryId, FoodAllocations $allocations, HandoverOtpService $otpService)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['on_the_way', 'picked_up', 'in_delivery', 'delivered'])],
>>>>>>> Stashed changes
            'received_quantity' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
            'final' => ['sometimes', 'boolean'],
        ]);
        $initial = Delivery::with('request')->findOrFail($deliveryId);
        $transitionedTo = null;
        $openedConflict = false;

        $delivery = DB::transaction(function () use ($request, $initial, $data, $allocations, &$transitionedTo, &$openedConflict) {
            $food = Food::with('restaurant')->lockForUpdate()->findOrFail($initial->request->food_id);
            $benefit = FoodRequest::with(['food.restaurant', 'beneficiary'])->lockForUpdate()->findOrFail($initial->request_id);
            $delivery = Delivery::lockForUpdate()->findOrFail($initial->id);
            abort_unless($delivery->volunteer_id === $request->user()->id, 403, 'Not your delivery');

            $next = $data['status'];
            $received = isset($data['received_quantity']) ? (float) $data['received_quantity'] : null;
            if ($delivery->status === $next && ($next !== 'delivered' || $received === null || $received === (float) $benefit->received_quantity)) {
                return $delivery;
            }
            abort_unless($food->expirationCondition(now()) !== 'expired' && $benefit->status === 'in_progress', 409, 'This delivery is closed or expired.');
            abort_unless(($delivery->status === 'on_the_way' && $next === 'picked_up')
                || ($delivery->status === 'picked_up' && $next === 'delivered'), 409, 'Invalid delivery transition.');

<<<<<<< Updated upstream
            if ($next === 'delivered') {
                $allocations->receive($food, $benefit, $received, $request->boolean('final'));
                if ($benefit->status !== 'completed') {
                    return $delivery;
                }
            }
            $delivery->update(['status' => $next]);
=======
            $validTransition = ($delivery->status === 'on_the_way' && $next === 'picked_up')
                || ($delivery->status === 'picked_up' && in_array($next, ['in_delivery', 'delivered'], true))
                || ($delivery->status === 'in_delivery' && $next === 'delivered');
            abort_unless($validTransition, 409, 'Invalid delivery transition.');

            $prevStatus = $benefit->status;

            if ($next === 'picked_up') {
                $allocations->recordCollection($food, $benefit);
                $updates = ['volunteer_confirmed_pickup_at' => now()];
                if ($benefit->conflict_status === 'open' && $benefit->donor_confirmed_at !== null) {
                    $updates['conflict_status'] = null;
                }
                $benefit->update($updates);
                $delivery->update(['status' => 'picked_up', 'picked_up_at' => now()]);
                RequestAuditLogger::record($benefit, 'picked_up', $prevStatus, $benefit->status, $request->user(), 'Volunteer marked food picked up from donor.', ['delivery_id' => $delivery->id]);
                $transitionedTo = 'picked_up';

                return $delivery;
            }

            if ($next === 'in_delivery') {
                $delivery->update(['status' => 'in_delivery']);
                RequestAuditLogger::record($benefit, 'in_delivery', $prevStatus, $benefit->status, $request->user(), 'Volunteer marked delivery as in transit.', ['delivery_id' => $delivery->id]);
                $transitionedTo = 'in_delivery';

                return $delivery;
            }

            // $next === 'delivered'
            $benefit->update(['volunteer_confirmed_delivery_at' => now()]);
            if ($request->boolean('await_beneficiary_confirmation')) {
                $benefit->update(['conflict_status' => 'open']);
                $delivery->update(['status' => 'delivered', 'delivered_at' => now()]);
                RequestAuditLogger::record($benefit, 'conflict_opened', $prevStatus, $benefit->status, $request->user(), 'Volunteer confirmed delivery awaiting beneficiary confirmation.', ['delivery_id' => $delivery->id]);
                $openedConflict = true;

                return $delivery;
            }

            $allocations->receive($food, $benefit, $received, $request->boolean('final'));
            if ($benefit->status !== 'completed') {
                return $delivery;
            }
            $delivery->update(['status' => 'delivered', 'delivered_at' => now()]);
            RequestAuditLogger::record($benefit, 'delivered', $prevStatus, 'completed', $request->user(), 'Volunteer completed food delivery.', ['delivery_id' => $delivery->id]);
            $transitionedTo = 'delivered';
>>>>>>> Stashed changes

            return $delivery;
        }, 3);

<<<<<<< Updated upstream
        return new DeliveryResource($delivery->load(self::RELATIONS));
    }
=======
        $freshReq = $delivery->request->fresh(['food.restaurant', 'beneficiary', 'delivery']);
        if (in_array($delivery->status, ['picked_up', 'in_delivery'], true)) {
            $otpService->issueDeliveryReceiptOtp($freshReq);
        }
        if ($transitionedTo !== null && $freshReq) {
            $freshReq->food?->restaurant?->notify(new DeliveryStageNotification($freshReq, $transitionedTo, 'restaurant'));
            $freshReq->beneficiary?->notify(new DeliveryStageNotification($freshReq, $transitionedTo, 'beneficiary'));
        }
        if ($openedConflict && $freshReq) {
            User::where('role', 'admin')->where('is_deleted', false)
                ->each(fn (User $admin) => $admin->notify(new DualConfirmationConflictNotification(
                    $freshReq,
                    $freshReq->detectConflictType() ?? 'volunteer_without_beneficiary',
                    'Volunteer marked delivered without beneficiary confirmation.'
                )));
        }

        return new DeliveryResource($delivery->load(self::RELATIONS));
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
>>>>>>> Stashed changes
}
