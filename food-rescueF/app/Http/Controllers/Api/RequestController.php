<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RequestResource;
use App\Models\Beneficiary;
use App\Models\BenefitRating;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
use App\Models\Volunteer;
use App\Services\BeneficiaryLimits;
use App\Services\FoodAllocations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RequestController extends Controller
{
<<<<<<< Updated upstream
    private const RELATIONS = ['food.restaurant', 'food.category', 'beneficiary', 'delivery.volunteer'];
=======
    private const RELATIONS = ['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer', 'rating'];

    public function dailyLimit(Request $request, BeneficiaryLimits $limits)
    {
        $user = $request->user();

        return response()->json($limits->usageSummary($user->id, $user->beneficiary()->first(), now()));
    }
>>>>>>> Stashed changes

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

            return $food->requests()->create([
                'beneficiary_id' => $user->id,
                'beneficiary_type' => $profile?->beneficiary_type ?? Beneficiary::INDIVIDUAL,
                'type' => $data['type'],
                'notes' => $data['notes'] ?? null,
                'delivery_address' => $data['delivery_address'] ?? null,
                'status' => 'pending',
                'requested_quantity' => $quantity,
                'unit' => $food->unit,
            ]);
        }, 3);

        return new RequestResource($benefit->load(self::RELATIONS));
    }

    public function mine(Request $request)
    {
        $query = FoodRequest::with(self::RELATIONS)->where('beneficiary_id', $request->user()->id);

        $scope = $request->query('scope');
        if ($scope === 'active') {
            $query->whereIn('status', ['pending', 'accepted', 'in_progress']);
        } elseif ($scope === 'history') {
            $query->whereIn('status', ['completed', 'rejected', 'cancelled']);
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
            $query->where(function ($w) use ($q) {
                $w->whereHas('food', fn ($f) => $f->where('title', 'like', "%$q%"))
                    ->orWhereHas('food.restaurant', fn ($r) => $r->where('full_name', 'like', "%$q%"))
                    ->orWhere('delivery_address', 'like', "%$q%")
                    ->orWhere('notes', 'like', "%$q%");
            });
        }

        return RequestResource::collection($query->latest()->get());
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
            $allocations->reserve($food, $benefit);
        });
    }

    public function reject(Request $request, int $id)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        return $this->change($id, function (Food $food, FoodRequest $benefit) use ($request, $data) {
            abort_unless($food->user_id === $request->user()->id, 403, 'Not your listing');
            abort_unless($benefit->status === 'pending', 400, 'Request already handled');
            $benefit->update(['status' => 'rejected', 'rejection_reason' => $data['reason'] ?? null]);
        });
    }

    public function cancel(Request $request, int $id, FoodAllocations $allocations)
    {
        return $this->change($id, function (Food $food, FoodRequest $benefit) use ($request, $allocations) {
            $user = $request->user();
            abort_unless(($user->role === 'restaurant' && $food->user_id === $user->id)
                || ($user->role === 'beneficiary' && $benefit->beneficiary_id === $user->id), 403);
            abort_unless(in_array($benefit->status, ['pending', ...FoodRequest::RESERVED], true), 409, 'This request cannot be cancelled.');
            abort_if($benefit->delivery?->status === 'picked_up', 409, 'Confirm delivery before closing a picked-up request.');
            $allocations->cancel($food, $benefit);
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
            $allocations->receive($food, $benefit, $received, $request->boolean('final'));
        });
    }

    public function rate(Request $request, int $id)
    {
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'feedback' => ['nullable', 'string', 'max:1000'],
        ]);

        $benefit = DB::transaction(function () use ($request, $id, $data) {
            $benefit = FoodRequest::with(['food', 'delivery', 'rating'])->lockForUpdate()->findOrFail($id);
            abort_unless($benefit->beneficiary_id === $request->user()->id, 403);
            abort_unless($benefit->status === 'completed', 409, 'Only completed benefit requests can be rated.');
            abort_if($benefit->rating()->exists(), 409, 'This request has already been rated.');

            $volunteerId = $benefit->delivery?->volunteer_id;
            $feedback = isset($data['feedback']) && trim($data['feedback']) !== '' ? trim($data['feedback']) : null;

            BenefitRating::create([
                'request_id' => $benefit->id,
                'beneficiary_id' => $request->user()->id,
                'donor_id' => $benefit->food->user_id,
                'volunteer_id' => $volunteerId,
                'rating' => (int) $data['rating'],
                'feedback' => $feedback,
            ]);

            if ($volunteerId !== null) {
                $avg = BenefitRating::where('volunteer_id', $volunteerId)->avg('rating');
                if ($avg !== null) {
                    Volunteer::where('user_id', $volunteerId)->update(['rating_avg' => round((float) $avg, 2)]);
                }
            }

            return $benefit;
        }, 3);

        return (new RequestResource($benefit->fresh()->load(self::RELATIONS)))
            ->response()
            ->setStatusCode(201);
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
