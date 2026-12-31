<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Http\Resources\RequestResource;
use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Notifications\DeliveryAssignedNotification;
use App\Notifications\RequestStatusNotification;
use App\Services\MatchingService;
use App\Services\NotificationDispatcher;
use App\Services\RequestAuditLogger;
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

        $query = Delivery::with(['request.delivery.volunteer', 'request.food.restaurant', 'request.food.donorOrganization', 'request.beneficiary.beneficiary', 'volunteer']);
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

        $unassigned = FoodRequest::with(['food.restaurant', 'beneficiary', 'delivery.volunteer'])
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
        $previousDelivery = null;
        $delivery = DB::transaction(function () use ($request, $foodId, $requestId, $data, &$previousDelivery) {
            // Always lock foods before requests to prevent AB-BA InnoDB deadlocks with cancel/receive endpoints.
            $food = Food::with('donorOrganization')->lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::with(['food', 'beneficiary.beneficiary'])->lockForUpdate()->findOrFail($requestId);
            abort_unless($benefit->type === 'delivery', 422, 'Only delivery requests can be assigned to volunteers.');
            abort_unless(in_array($benefit->status, ['accepted', 'in_progress'], true) && $food->expirationCondition(now()) !== 'expired',
                409, 'Request is not eligible for delivery assignment.');

            $volunteer = User::where('role', 'volunteer')->whereKey($data['volunteer_id'])->with('volunteer')->firstOrFail();
            abort_if($volunteer->is_deleted || $volunteer->trashed() || $volunteer->volunteer?->blocksAccess(),
                422, 'Selected volunteer account is not active or approved.');

            $activeDelivery = $benefit->deliveries()->with('volunteer')->whereIn('status', Delivery::ACTIVE_STATUSES)->lockForUpdate()->first();
            if ($activeDelivery) {
                abort_unless($request->boolean('reassign') && in_array($activeDelivery->status, ['awaiting_acceptance', 'on_the_way'], true),
                    409, 'This request already has an active delivery.');
                $activeDelivery->update([
                    'status' => 'cancelled',
                    'decline_reason' => 'Reassigned by administration',
                ]);
                $previousDelivery = $activeDelivery->fresh(['request.food', 'volunteer']);
                if ($benefit->status === 'in_progress') {
                    $benefit->update(['status' => 'accepted']);
                }
                $benefit->handoverOtps()->whereNull('verified_at')->delete();
            }

            $assignedAt = now();
            $deadlineMinutes = PlatformSetting::urgentMatchingConfig()['volunteer_acceptance_deadline_minutes'];

            $created = $benefit->deliveries()->create([
                'volunteer_id' => $volunteer->id,
                'status' => 'awaiting_acceptance',
                'assigned_by' => $request->user()->id,
                'assigned_at' => $assignedAt,
                'acceptance_deadline_at' => $assignedAt->copy()->addMinutes($deadlineMinutes),
                'pickup_address' => $food->location ?? $food->donorOrganization?->address,
                'pickup_latitude' => $food->pickup_latitude ?? $food->donorOrganization?->latitude,
                'pickup_longitude' => $food->pickup_longitude ?? $food->donorOrganization?->longitude,
                'delivery_address' => $benefit->delivery_address ?? $benefit->beneficiary?->beneficiary?->address,
                'delivery_latitude' => $benefit->delivery_latitude ?? $benefit->beneficiary?->beneficiary?->latitude,
                'delivery_longitude' => $benefit->delivery_longitude ?? $benefit->beneficiary?->beneficiary?->longitude,
            ]);

            RequestAuditLogger::record(
                $benefit,
                'volunteer_assigned',
                $benefit->status,
                $benefit->status,
                $request->user(),
                "Assigned volunteer {$volunteer->full_name} with {$deadlineMinutes}-minute acceptance window.",
                ['delivery_id' => $created->id, 'volunteer_id' => $volunteer->id]
            );

            return $created;
        }, 3);

        $delivery->load(['request.food.restaurant', 'request.food.donorOrganization', 'request.beneficiary.beneficiary', 'volunteer']);
        $dispatcher = app(NotificationDispatcher::class);

        if ($previousDelivery && $previousDelivery->volunteer && $previousDelivery->volunteer_id !== $delivery->volunteer_id) {
            $dispatcher->send(
                $previousDelivery->volunteer,
                new DeliveryAssignedNotification($previousDelivery, 'reassigned'),
                dedupeKey: "delivery_reassigned:{$previousDelivery->id}",
                eventType: 'delivery_reassigned',
                subjectType: 'delivery',
                subjectId: $previousDelivery->id,
            );
        }

        // 6.4 Volunteer notification with locations, food summary, and acceptance deadline.
        $dispatcher->send(
            $delivery->volunteer,
            new DeliveryAssignedNotification($delivery, 'assigned'),
            dedupeKey: "delivery_assigned:{$delivery->id}:volunteer",
            eventType: 'delivery_assigned',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );
        // 6.3 #2 Donor notification that a volunteer was assigned.
        $dispatcher->send(
            $delivery->request?->food?->restaurant,
            new RequestStatusNotification($delivery->request, 'donor_volunteer_assigned', 'restaurant', extra: [
                'delivery_id' => $delivery->id,
                'volunteer_name' => $delivery->volunteer?->full_name,
            ]),
            dedupeKey: "delivery_assigned:{$delivery->id}:restaurant",
            eventType: 'donor_volunteer_assigned',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );
        // 6.5 #1 Beneficiary notification that a volunteer was assigned.
        $dispatcher->send(
            $delivery->request?->beneficiary,
            new RequestStatusNotification($delivery->request, 'beneficiary_volunteer_assigned', 'beneficiary', extra: [
                'delivery_id' => $delivery->id,
            ]),
            dedupeKey: "delivery_assigned:{$delivery->id}:beneficiary",
            eventType: 'beneficiary_volunteer_assigned',
            subjectType: 'delivery',
            subjectId: $delivery->id,
        );

        return response()->json(new DeliveryResource($delivery), 201);
    }
}
