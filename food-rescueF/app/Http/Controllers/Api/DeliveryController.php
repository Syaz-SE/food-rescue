<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Http\Resources\RequestResource;
use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
use App\Notifications\DeliveryAssignedNotification;
use App\Services\FoodAllocations;
use App\Services\HandoverOtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeliveryController extends Controller
{
    private const RELATIONS = ['request.food.restaurant', 'request.beneficiary', 'volunteer'];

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
            $food = Food::lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::lockForUpdate()->findOrFail($requestId);
            abort_unless($benefit->type === 'delivery' && $benefit->status === 'accepted'
                && $food->expirationCondition(now()) !== 'expired', 400, 'Not ready for delivery');
            abort_if($benefit->deliveries()->whereIn('status', Delivery::ACTIVE_STATUSES)->exists(), 400, 'Already assigned');

            $delivery = $benefit->deliveries()->create([
                'volunteer_id' => $request->user()->id,
                'status' => 'on_the_way',
                'accepted_at' => now(),
            ]);
            $benefit->update(['status' => 'in_progress']);

            return $delivery;
        }, 3);

        $otpService->issueForRequest($delivery->request->fresh());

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
            abort_unless($food->expirationCondition(now()) !== 'expired', 409, 'This donation has expired.');

            $delivery->update([
                'status' => 'on_the_way',
                'accepted_at' => now(),
            ]);
            $benefit->update(['status' => 'in_progress']);

            User::where('role', 'admin')->where('is_deleted', false)
                ->each(fn (User $admin) => $admin->notify(new DeliveryAssignedNotification($delivery->fresh('request.food'), 'accepted')));

            return $delivery;
        }, 3);

        $otpService->issueForRequest($delivery->request->fresh());

        return new DeliveryResource($delivery->load(self::RELATIONS));
    }

    public function declineAssignment(Request $request, int $deliveryId)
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

            $delivery->update([
                'status' => 'declined',
                'declined_at' => now(),
                'decline_reason' => $data['reason'],
            ]);
            if ($benefit->status === 'in_progress') {
                $benefit->update(['status' => 'accepted']);
            }
            $benefit->handoverOtps()->whereNull('verified_at')->delete();

            User::where('role', 'admin')->where('is_deleted', false)
                ->each(fn (User $admin) => $admin->notify(new DeliveryAssignedNotification($delivery->fresh('request.food'), 'declined', $data['reason'])));

            return $delivery;
        }, 3);

        return new DeliveryResource($delivery->load(self::RELATIONS));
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
        $delivery = DB::transaction(function () use ($request, $initial, $data, $allocations) {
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

                return $delivery;
            }

            if ($next === 'in_delivery') {
                $delivery->update(['status' => 'in_delivery']);

                return $delivery;
            }

            // $next === 'delivered'
            $benefit->update(['volunteer_confirmed_delivery_at' => now()]);
            if ($request->boolean('await_beneficiary_confirmation')) {
                $benefit->update(['conflict_status' => 'open']);
                $delivery->update(['status' => 'delivered', 'delivered_at' => now()]);

                return $delivery;
            }

            $allocations->receive($food, $benefit, $received, $request->boolean('final'));
            if ($benefit->status !== 'completed') {
                return $delivery;
            }
            $delivery->update(['status' => 'delivered', 'delivered_at' => now()]);

            return $delivery;
        }, 3);

        if (in_array($delivery->status, ['picked_up', 'in_delivery'], true)) {
            $otpService->issueDeliveryReceiptOtp($delivery->request->fresh());
        }

        return new DeliveryResource($delivery->load(self::RELATIONS));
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
