<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Http\Resources\RequestResource;
use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Services\FoodAllocations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeliveryController extends Controller
{
    private const RELATIONS = ['request.food.restaurant', 'request.beneficiary', 'volunteer'];

    public function available()
    {
        $items = FoodRequest::with(['food.restaurant', 'beneficiary'])
            ->where('type', 'delivery')->where('status', 'accepted')
            ->whereHas('food', fn ($food) => $food->unexpired(now()))
            ->whereDoesntHave('delivery')->latest()->get();

        return RequestResource::collection($items);
    }

    public function mine(Request $request)
    {
        return DeliveryResource::collection(Delivery::with(self::RELATIONS)->where('volunteer_id', $request->user()->id)->latest()->get());
    }

    public function accept(Request $request, int $requestId)
    {
        $foodId = FoodRequest::findOrFail($requestId)->food_id;
        $delivery = DB::transaction(function () use ($request, $requestId, $foodId) {
            $food = Food::lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::lockForUpdate()->findOrFail($requestId);
            abort_unless($benefit->type === 'delivery' && $benefit->status === 'accepted'
                && $food->expirationCondition(now()) !== 'expired', 400, 'Not ready for delivery');
            abort_if($benefit->delivery()->exists(), 400, 'Already assigned');

            $delivery = $benefit->delivery()->create(['volunteer_id' => $request->user()->id, 'status' => 'on_the_way']);
            $benefit->update(['status' => 'in_progress']);

            return $delivery;
        }, 3);

        return new DeliveryResource($delivery->load(self::RELATIONS));
    }

    public function updateStatus(Request $request, int $deliveryId, FoodAllocations $allocations)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['on_the_way', 'picked_up', 'delivered'])],
            'received_quantity' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
            'final' => ['sometimes', 'boolean'],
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
            abort_unless(($delivery->status === 'on_the_way' && $next === 'picked_up')
                || ($delivery->status === 'picked_up' && $next === 'delivered'), 409, 'Invalid delivery transition.');

            if ($next === 'delivered') {
                $allocations->receive($food, $benefit, $received, $request->boolean('final'));
                if ($benefit->status !== 'completed') {
                    return $delivery;
                }
            }
            $delivery->update(['status' => $next]);

            return $delivery;
        }, 3);

        return new DeliveryResource($delivery->load(self::RELATIONS));
    }
}
