<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Models\Delivery;
use App\Models\User;
use App\Models\Volunteer;
use App\Notifications\AccountStatusNotification;
use App\Services\NotificationDispatcher;
use App\Services\VolunteerRegistrationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminVolunteerController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'review_status' => ['nullable', Rule::in([Volunteer::INCOMPLETE, Volunteer::PENDING, Volunteer::APPROVED, Volunteer::REJECTED, Volunteer::LEGACY])],
            'availability_status' => ['nullable', Rule::in(['available', 'unavailable'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $users = $this->volunteers();
        if (($search = $filters['search'] ?? '') !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $users->where(fn (Builder $q) => $q
                ->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('volunteer', fn (Builder $v) => $v
                    ->whereRaw("LOWER(COALESCE(full_name, '')) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("COALESCE(phone_number, '') LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(COALESCE(vehicle_type, '')) LIKE ? ESCAPE '!'", [$term])));
        }
        if (isset($filters['status'])) {
            $active = fn (Builder $q) => $q->whereNull('users.deleted_at')->where('is_deleted', false)
                ->whereDoesntHave('volunteer', fn (Builder $v) => $v->blocksAccess());
            $filters['status'] === 'active' ? $users->where($active) : $users->whereNot($active);
        }
        if (isset($filters['review_status'])) {
            if ($filters['review_status'] === Volunteer::LEGACY) {
                $users->whereDoesntHave('volunteer', fn (Builder $v) => $v->whereNotNull('review_status'));
            } else {
                $users->whereHas('volunteer', fn (Builder $v) => $v->where('review_status', $filters['review_status']));
            }
        }
        if (isset($filters['availability_status'])) {
            $users->whereHas('volunteer', fn (Builder $v) => $v->where('availability_status', $filters['availability_status']));
        }

        $paginator = $users->latest()->orderByDesc('id')->paginate(25);
        $ids = $paginator->getCollection()->pluck('id')->all();
        $deliveriesByVol = empty($ids)
            ? collect()
            : Delivery::whereIn('volunteer_id', $ids)->get()->groupBy('volunteer_id');

        $page = $paginator->through(
            fn (User $user) => $this->summary($user, $this->computePerformance($deliveriesByVol->get($user->id, collect())))
        );

        return $this->privateJson($page->toArray());
    }

    public function show(int $id, VolunteerRegistrationService $service)
    {
        $user = $this->volunteers()->findOrFail($id);
        $profile = $user->volunteer;
        $perf = $this->performance($user->id);
        $summary = $this->summary($user, $perf);
        $summary['registration']['reason'] = $profile?->status_reason;

        $deliveries = Delivery::with(['request.food.restaurant', 'request.beneficiary'])
            ->where('volunteer_id', $user->id)
            ->latest()
            ->limit(25)
            ->get();

        return $this->privateJson($summary + [
            'account_email' => $user->email,
            'profile' => $profile?->only([
                ...VolunteerRegistrationService::PROFILE_FIELDS,
                'national_id',
                'availability_status',
                'rating_avg',
                'reviewed_by',
                'reviewed_at',
            ]),
            'documents' => $profile ? $service->documents($profile) : [],
            'performance' => $perf,
            'recent_deliveries' => DeliveryResource::collection($deliveries)->resolve(),
        ]);
    }

    public function document(Request $request, int $id, string $document, VolunteerRegistrationService $service)
    {
        $data = $request->validate(['version' => ['sometimes', 'integer', 'min:0']]);
        $profile = $this->volunteers()->findOrFail($id)->volunteer;
        abort_if(isset($data['version']) && $profile?->workflow_version !== (int) $data['version'], 409);

        return $service->download($profile, $document);
    }

    public function review(Request $request, int $id, VolunteerRegistrationService $service)
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['required_if:decision,reject', 'nullable', 'string', 'max:1000'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        $service->review($id, (int) $data['version'], $data['decision'] === 'approve', $data['reason'] ?? null, $request->user());

        return $this->show($id, $service);
    }

    public function activation(Request $request, int $id, VolunteerRegistrationService $service)
    {
        $data = $request->validate([
            'active' => ['required', 'boolean'],
            'reason' => [Rule::requiredIf(!$request->boolean('active')), 'nullable', 'string', 'max:1000'],
        ]);
        $active = (bool) $data['active'];

        [$user, $changed] = DB::transaction(function () use ($id, $active, $data) {
            $user = User::where('role', 'volunteer')->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($user->volunteer?->blocksAccess(), 409, 'Volunteer registration must be approved before changing activation.');
            $changed = false;
            if ($user->is_deleted === $active) {
                $user->update(['is_deleted' => !$active]);
                $user->tokens()->delete();
                $changed = true;
            }

            return [$user->fresh(), $changed];
        });

        if ($changed) {
            app(NotificationDispatcher::class)->send(
                $user,
                new AccountStatusNotification($active, $data['reason'] ?? null),
                allowInactive: true,
            );
        }

        return $this->show($id, $service);
    }

    private function volunteers(): Builder
    {
        return User::withTrashed()->where('role', 'volunteer')->with('volunteer');
    }

    private function summary(User $user, ?array $perf = null): array
    {
        $profile = $user->volunteer;
        $registration = ($profile ?? new Volunteer)->registration();
        unset($registration['reason']);
        $allowed = !$user->is_deleted && !$user->trashed();
        $registration['is_active'] = $allowed && !$profile?->blocksAccess();
        $perf ??= $this->performance($user->id);

        return [
            'id' => $user->id,
            'name' => $profile?->full_name ?? $user->full_name,
            'account_name' => $user->full_name,
            'phone_number' => $profile?->phone_number ?? $user->phone,
            'address' => $profile?->address ?? $user->address,
            'vehicle_type' => $profile?->vehicle_type,
            'availability_status' => $profile?->availability_status ?? 'available',
            'active_assignments_count' => $perf['active_assignments_count'],
            'completed_tasks' => $perf['completed_tasks'],
            'acceptance_rate' => $perf['acceptance_rate'],
            'avg_delivery_minutes' => $perf['avg_delivery_minutes'],
            'created_at' => $user->created_at?->toIso8601String(),
            'registration' => $registration,
            'can_review' => $allowed && $profile?->review_status === Volunteer::PENDING,
        ];
    }

    public function performance(int $volunteerUserId): array
    {
        return $this->computePerformance(Delivery::where('volunteer_id', $volunteerUserId)->get());
    }

    private function computePerformance($deliveries): array
    {
        $active = $deliveries->whereIn('status', ['awaiting_acceptance', 'on_the_way', 'picked_up', 'in_delivery'])->count();
        $completed = $deliveries->where('status', 'delivered');
        $declined = $deliveries->where('status', 'declined')->count();
        $decided = $deliveries->whereNotIn('status', ['awaiting_acceptance'])->count();
        $accepted = $decided - $declined;
        $acceptanceRate = $decided > 0 ? round(($accepted / $decided) * 100, 1) : 100.0;

        $durations = [];
        foreach ($completed as $delivery) {
            $start = $delivery->picked_up_at ?? $delivery->accepted_at ?? $delivery->created_at;
            $end = $delivery->delivered_at ?? $delivery->updated_at;
            if ($start && $end && $end->greaterThanOrEqualTo($start)) {
                $durations[] = $start->diffInMinutes($end);
            }
        }
        $avgMinutes = count($durations) > 0 ? round(array_sum($durations) / count($durations), 1) : null;

        return [
            'active_assignments_count' => $active,
            'completed_tasks' => $completed->count(),
            'declined_tasks' => $declined,
            'total_offered' => $deliveries->count(),
            'acceptance_rate' => $acceptanceRate,
            'avg_delivery_minutes' => $avgMinutes,
        ];
    }

    private function privateJson(array $data)
    {
        return response()->json($data, headers: ['Cache-Control' => 'private, no-store']);
    }
}
