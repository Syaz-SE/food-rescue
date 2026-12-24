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
use App\Services\MatchingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminDeliveryController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Delivery::STATUSES)],
            'volunteer_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $query = Delivery::with(['request.food.restaurant', 'request.beneficiary', 'volunteer']);
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['volunteer_id'])) {
            $query->where('volunteer_id', $filters['volunteer_id']);
        }
        if (($search = trim($filters['search'] ?? '')) !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($q) use ($term) {
                $q->whereHas('volunteer', fn ($v) => $v->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term]))
                    ->orWhereHas('request.food', fn ($f) => $f->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term]))
                    ->orWhereHas('request.beneficiary', fn ($b) => $b->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term]));
            });
        }

        $unassigned = FoodRequest::with(['food.restaurant', 'beneficiary', 'deliveries'])
            ->where('type', 'delivery')
            ->where('status', 'accepted')
            ->whereHas('food', fn ($f) => $f->unexpired(now()))
            ->whereDoesntHave('deliveries', fn ($d) => $d->whereIn('status', Delivery::ACTIVE_STATUSES))
            ->latest()
            ->get();

        return response()->json([
            'deliveries' => DeliveryResource::collection($query->latest()->get())->resolve(),
            'unassigned_requests' => RequestResource::collection($unassigned)->resolve(),
            'statuses' => Delivery::STATUSES,
        ]);
    }

    public function suggestedVolunteers(int $requestId, MatchingService $matching)
    {
        $benefit = FoodRequest::with(['food.donorOrganization', 'beneficiary.beneficiary'])->findOrFail($requestId);
        abort_unless($benefit->type === 'delivery', 422, 'Volunteers are only suggested for delivery requests.');

        return response()->json([
            'request_id' => $benefit->id,
            'volunteers' => $matching->suggestVolunteersForRequest($benefit),
        ]);
    }

    public function assignVolunteer(Request $request, int $requestId)
    {
        $data = $request->validate([
            'volunteer_id' => ['required', 'integer', 'exists:users,id'],
            'reassign' => ['sometimes', 'boolean'],
        ]);

        $foodId = FoodRequest::findOrFail($requestId)->food_id;
        $delivery = DB::transaction(function () use ($request, $foodId, $requestId, $data) {
            // Always lock foods before requests to prevent AB-BA InnoDB deadlocks with cancel/receive endpoints.
            $food = Food::lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::with('food')->lockForUpdate()->findOrFail($requestId);
            abort_unless($benefit->type === 'delivery', 422, 'Only delivery requests can be assigned to volunteers.');
            abort_unless(in_array($benefit->status, ['accepted', 'in_progress'], true) && $food->expirationCondition(now()) !== 'expired',
                409, 'Request is not eligible for delivery assignment.');

            $volunteer = User::where('role', 'volunteer')->whereKey($data['volunteer_id'])->with('volunteer')->firstOrFail();
            abort_if($volunteer->is_deleted || $volunteer->trashed() || $volunteer->volunteer?->blocksAccess(),
                422, 'Selected volunteer account is not active or approved.');

            $activeDelivery = $benefit->deliveries()->whereIn('status', Delivery::ACTIVE_STATUSES)->first();
            if ($activeDelivery) {
                abort_unless($request->boolean('reassign') && in_array($activeDelivery->status, ['awaiting_acceptance', 'on_the_way'], true),
                    409, 'This request already has an active delivery.');
                $activeDelivery->update([
                    'status' => 'cancelled',
                    'decline_reason' => 'Reassigned by administration',
                ]);
                if ($benefit->status === 'in_progress') {
                    $benefit->update(['status' => 'accepted']);
                }
                $benefit->handoverOtps()->whereNull('verified_at')->delete();
            }

            $delivery = $benefit->deliveries()->create([
                'volunteer_id' => $volunteer->id,
                'status' => 'awaiting_acceptance',
                'assigned_by' => $request->user()->id,
                'assigned_at' => now(),
            ]);

            $volunteer->notify(new DeliveryAssignedNotification($delivery->fresh('request.food'), 'assigned'));

            return $delivery;
        }, 3);

        return response()->json(new DeliveryResource($delivery->load(['request.food.restaurant', 'request.beneficiary', 'volunteer'])), 201);
    }
}
