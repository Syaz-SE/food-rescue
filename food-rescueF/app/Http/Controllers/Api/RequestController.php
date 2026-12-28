<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RequestResource;
use App\Models\Beneficiary;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
<<<<<<< Updated upstream
use App\Services\BeneficiaryLimits;
use App\Services\FoodAllocations;
=======
use App\Notifications\DualConfirmationConflictNotification;
use App\Notifications\RequestCancelledNotification;
use App\Notifications\RequestDecisionNotification;
use App\Services\BeneficiaryLimits;
use App\Services\FoodAllocations;
use App\Services\HandoverOtpService;
use App\Services\RequestAuditLogger;
>>>>>>> Stashed changes
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RequestController extends Controller
{
    private const RELATIONS = ['food.restaurant', 'food.category', 'beneficiary', 'delivery.volunteer'];

    public function store(Request $request, BeneficiaryLimits $limits, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'food_id' => ['required', 'exists:foods,id'],
            'type' => ['required', Rule::in(['pickup', 'delivery'])],
            'notes' => ['nullable', 'string', 'max:1024'],
            'delivery_address' => ['nullable', 'string', 'max:1024'],
            'requested_quantity' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
        ]);
        if ($data['type'] === 'delivery' && empty($data['delivery_address'])) {
            return response()->json(['detail' => 'Delivery address required for delivery'], 400);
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

<<<<<<< Updated upstream
            return $food->requests()->create([
=======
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
>>>>>>> Stashed changes
                'beneficiary_id' => $user->id,
                'beneficiary_type' => $profile?->beneficiary_type ?? Beneficiary::INDIVIDUAL,
                'type' => $data['type'],
                'notes' => $data['notes'] ?? null,
                'delivery_address' => $data['delivery_address'] ?? null,
                'status' => 'pending',
                'requested_quantity' => $quantity,
                'unit' => $food->unit,
            ]);
            RequestAuditLogger::record($created, 'created', null, 'pending', $user, 'Beneficiary submitted benefit request.');

            return $created;
        }, 3);

        return new RequestResource($benefit->load(self::RELATIONS));
    }

    public function mine(Request $request)
    {
        return RequestResource::collection(FoodRequest::with(self::RELATIONS)->where('beneficiary_id', $request->user()->id)->latest()->get());
    }

    public function forRestaurant(Request $request)
    {
        $items = FoodRequest::with(self::RELATIONS)->whereHas('food', fn ($food) => $food->where('user_id', $request->user()->id))->latest()->get();

        return RequestResource::collection($items);
    }

    public function accept(Request $request, int $id, FoodAllocations $allocations)
    {
        return $this->change($id, function (Food $food, FoodRequest $benefit) use ($request, $allocations) {
            abort_unless($food->user_id === $request->user()->id, 403, 'Not your listing');
            abort_unless($benefit->status === 'pending', 400, 'Request already handled');
            $prevStatus = $benefit->status;
            $allocations->reserve($food, $benefit);
<<<<<<< Updated upstream
=======
            $benefit->update(['approved_by' => $request->user()->id, 'approved_at' => now()]);
            RequestAuditLogger::record($benefit, 'accepted', $prevStatus, 'accepted', $request->user(), 'Donor accepted benefit request.');
            $benefit->beneficiary?->notify(new RequestDecisionNotification($benefit->fresh('food'), 'accepted'));
>>>>>>> Stashed changes
        });
    }

    public function reject(Request $request, int $id)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        return $this->change($id, function (Food $food, FoodRequest $benefit) use ($request, $data) {
            abort_unless($food->user_id === $request->user()->id, 403, 'Not your listing');
            abort_unless($benefit->status === 'pending', 400, 'Request already handled');
            $prevStatus = $benefit->status;
            $benefit->update(['status' => 'rejected', 'rejection_reason' => $data['reason'] ?? null]);
<<<<<<< Updated upstream
        });
=======
            RequestAuditLogger::record($benefit, 'rejected', $prevStatus, 'rejected', $request->user(), $data['reason'] ?? null);
            $benefit->beneficiary?->notify(new RequestDecisionNotification($benefit->fresh('food'), 'rejected', $data['reason'] ?? null));
        });

        return new DonorRequestResource($benefit->load(['food.restaurant', 'food.category', 'delivery.volunteer']));
    }

    public function handoverOtp(Request $request, int $id, HandoverOtpService $otpService)
    {
        $benefit = FoodRequest::with(['food', 'delivery'])->findOrFail($id);

        return response()->json(
            $otpService->revealForRecipient($benefit, $request->user()),
            headers: ['Cache-Control' => 'private, no-store']
        );
    }

    /**
     * Requirement 5.3.5 & 6.2.1: Donor views pickup OTP to show to the assigned volunteer.
     */
    public function donorPickupOtp(Request $request, int $id, HandoverOtpService $otpService)
    {
        $benefit = FoodRequest::with(['food', 'delivery'])->findOrFail($id);

        return response()->json(
            $otpService->revealDonorPickupOtp($benefit, $request->user()),
            headers: ['Cache-Control' => 'private, no-store']
        );
    }

    /**
     * Requirement 6.6.5: Full historical audit trail of status transitions and dual confirmations.
     */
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
>>>>>>> Stashed changes
    }

    public function cancel(Request $request, int $id, FoodAllocations $allocations)
    {
        return $this->change($id, function (Food $food, FoodRequest $benefit) use ($request, $allocations) {
            $user = $request->user();
            abort_unless(($user->role === 'restaurant' && $food->user_id === $user->id)
                || ($user->role === 'beneficiary' && $benefit->beneficiary_id === $user->id), 403);
            abort_unless(in_array($benefit->status, ['pending', ...FoodRequest::RESERVED], true), 409, 'This request cannot be cancelled.');
<<<<<<< Updated upstream
            abort_if($benefit->delivery?->status === 'picked_up', 409, 'Confirm delivery before closing a picked-up request.');
            $allocations->cancel($food, $benefit);
=======
            abort_if($benefit->handover_verified_at !== null, 409, 'This request cannot be cancelled after verified handover.');
            if ($user->role === 'beneficiary') {
                abort_if($benefit->donor_confirmed_at !== null, 409, 'This request cannot be cancelled after donor handover confirmation.');
            }
            abort_if(in_array($benefit->delivery?->status, ['picked_up', 'in_delivery', 'delivered'], true), 409, 'Confirm delivery before closing a picked-up or delivered request.');

            $wasReserved = in_array($benefit->status, FoodRequest::RESERVED, true);
            $activeVolunteer = $benefit->delivery && in_array($benefit->delivery->status, \App\Models\Delivery::ACTIVE_STATUSES, true)
                ? $benefit->delivery->volunteer
                : null;

            $prevStatus = $benefit->status;
            $allocations->cancel($food, $benefit);
            RequestAuditLogger::record($benefit, 'cancelled', $prevStatus, 'cancelled', $user, 'Request cancelled by ' . $user->role . '.');

            $benefit->loadMissing(['food.restaurant', 'beneficiary']);
            if ($wasReserved) {
                if ($user->role === 'beneficiary') {
                    $food->restaurant?->notify(new RequestCancelledNotification($benefit, 'beneficiary', 'restaurant'));
                } else {
                    $benefit->beneficiary?->notify(new RequestCancelledNotification($benefit, 'restaurant', 'beneficiary'));
                }
                if ($activeVolunteer) {
                    $activeVolunteer->notify(new RequestCancelledNotification($benefit, $user->role, 'volunteer'));
                }
            }
        });
    }

    public function donorConfirmHandoff(Request $request, int $id)
    {
        return $this->change($request, $id, function (Food $food, FoodRequest $benefit) use ($request) {
            abort_unless($food->user_id === $request->user()->id, 403, 'Not your listing');
            abort_unless(in_array($benefit->status, FoodRequest::RESERVED, true), 409, 'Only reserved requests can confirm handoff.');
            $updates = [
                'donor_confirmed_at' => now(),
                'donor_confirmed_by' => $request->user()->id,
            ];
            $openedConflict = false;
            if ($benefit->type === 'delivery' && $benefit->volunteer_confirmed_pickup_at === null) {
                $updates['conflict_status'] = 'open';
                $openedConflict = true;
            } elseif ($benefit->conflict_status === 'open' && $benefit->volunteer_confirmed_pickup_at !== null) {
                $updates['conflict_status'] = null;
            }
            $benefit->update($updates);
            RequestAuditLogger::record($benefit, $openedConflict ? 'conflict_opened' : 'donor_handoff_confirmed', $benefit->status, $benefit->status, $request->user(), $openedConflict ? 'Donor confirmed handoff without volunteer pickup confirmation.' : 'Donor confirmed handoff.');
            if ($openedConflict) {
                $freshReq = $benefit->fresh('food');
                User::where('role', 'admin')->where('is_deleted', false)
                    ->each(fn (User $admin) => $admin->notify(new DualConfirmationConflictNotification(
                        $freshReq,
                        'donor_without_volunteer',
                        'Donor confirmed handoff without volunteer pickup confirmation.'
                    )));
            }
        });
    }

    public function reportConflict(Request $request, int $id)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        return $this->change($request, $id, function (Food $food, FoodRequest $benefit) use ($request, $data) {
            $user = $request->user();
            $involved = $food->user_id === $user->id
                || $benefit->beneficiary_id === $user->id
                || $benefit->delivery?->volunteer_id === $user->id;
            abort_unless($involved, 403);
            $benefit->update([
                'conflict_status' => 'open',
                'conflict_resolution_reason' => $data['reason'] ?? $benefit->conflict_resolution_reason,
            ]);
            RequestAuditLogger::record($benefit, 'conflict_reported', $benefit->status, $benefit->status, $user, $data['reason'] ?? 'Conflict reported by involved party.');
            $freshReq = $benefit->fresh('food');
            User::where('role', 'admin')->where('is_deleted', false)
                ->each(fn (User $admin) => $admin->notify(new DualConfirmationConflictNotification(
                    $freshReq,
                    $freshReq->detectConflictType() ?? 'manual_conflict',
                    $data['reason'] ?? null
                )));
>>>>>>> Stashed changes
        });
    }

    public function receive(Request $request, int $id, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'received_quantity' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
            'final' => ['sometimes', 'boolean'],
        ]);

        return $this->change($id, function (Food $food, FoodRequest $benefit) use ($request, $data, $allocations) {
            abort_unless($benefit->beneficiary_id === $request->user()->id, 403);
            abort_unless($benefit->type === 'pickup', 409, 'The assigned volunteer confirms delivery.');
            $received = isset($data['received_quantity']) ? (float) $data['received_quantity'] : null;
            if ($benefit->status === 'completed' && ($received === null || $received === (float) $benefit->received_quantity)) {
                return;
            }
            $prevStatus = $benefit->status;
            $allocations->receive($food, $benefit, $received, $request->boolean('final'));
            RequestAuditLogger::record($benefit, 'beneficiary_confirmed_receipt', $prevStatus, $benefit->status, $request->user(), 'Beneficiary confirmed food receipt.', ['received_quantity' => $benefit->received_quantity]);
        });
    }

    private function change(int $id, callable $apply)
    {
        $foodId = FoodRequest::findOrFail($id)->food_id;
        $benefit = DB::transaction(function () use ($foodId, $id, $apply) {
            $food = Food::lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::lockForUpdate()->findOrFail($id);
            $apply($food, $benefit);

            return $benefit;
        }, 3);

        return new RequestResource($benefit->load(self::RELATIONS));
    }
}
