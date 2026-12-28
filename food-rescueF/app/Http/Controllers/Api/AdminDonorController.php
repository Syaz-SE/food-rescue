<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FoodResource;
use App\Models\DonorOrganization;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\User;
use App\Notifications\DonorStatusNotification;
use App\Services\DonorOrganizationService;
use App\Services\NotificationDispatcher;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminDonorController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'donor_type' => ['nullable', Rule::in(['restaurant', 'bakery', 'food_store', 'other'])],
            'review_status' => ['nullable', Rule::in(['incomplete', 'pending', 'approved', 'rejected'])],
            'account_status' => ['nullable', Rule::in(['active', 'inactive'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $donors = User::query()->where('role', 'restaurant')->with('donorOrganization');
        if (($search = $filters['search'] ?? '') !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $donors->where(fn (Builder $user) => $user
                ->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('donorOrganization', fn (Builder $organization) => $organization->where(fn (Builder $profile) => $profile
                    ->whereRaw("LOWER(org_name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(contact_person) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("phone_number LIKE ? ESCAPE '!'", [$term]))));
        }
        if (isset($filters['donor_type'])) {
            $donors->whereHas('donorOrganization', fn (Builder $query) => $query->where('donor_type', $filters['donor_type']));
        }
        $review = $filters['review_status'] ?? null;
        if ($review === DonorOrganization::INCOMPLETE) {
            $donors->whereDoesntHave('donorOrganization');
        } elseif ($review) {
            $donors->whereHas('donorOrganization', fn ($query) => $query->where('review_status', $review));
        }
        if (!empty($filters['account_status'])) {
            $active = fn ($query) => $query->where('review_status', DonorOrganization::APPROVED)->where('is_active', true);
            if ($filters['account_status'] === 'active') {
                $donors->whereHas('donorOrganization', $active)->where('is_deleted', false);
            } else {
                $donors->where(fn ($query) => $query->where('is_deleted', true)->orWhereDoesntHave('donorOrganization', $active));
            }
        }

        return $this->privateJson($donors->latest()->orderByDesc('id')->paginate(30)->through(fn (User $donor) => $this->summary($donor)));
    }

    public function show(Request $request, int $id, DonorOrganizationService $organizations)
    {
        $request->validate(['include_donations' => ['sometimes', 'boolean']]);
        $donor = $this->donor($id);
        $statistics = $this->statistics($donor);
        $deliveredByUnit = $donor->foods()->whereNotNull('unit')->whereNotNull('original_quantity')
            ->selectRaw('unit, ROUND(SUM(COALESCE(received_quantity, 0)), 3) AS delivered_quantity')
            ->groupBy('unit')->orderBy('unit')->pluck('delivered_quantity', 'unit')
            ->map(fn ($v) => (float) $v)->all();
        $details = $this->summary($donor) + [
            'account_email' => $donor->email,
            'organization' => $organizations->details($donor->donorOrganization),
            'donation_count' => $statistics['total'],
            'donation_statistics' => $statistics,
            'delivered_by_unit' => $deliveredByUnit,
        ];
        if ($request->boolean('include_donations', true)) {
            $foods = $donor->foods()->with('category')->latest()->orderByDesc('id')->get();
            $foods->each(fn (Food $food) => $food->setRelation('restaurant', $donor));
            $details['donations'] = FoodResource::collection($foods)->resolve();
        }

        return $this->privateJson($details);
    }

    public function donations(Request $request, int $id)
    {
        $endDate = ['nullable', 'date_format:Y-m-d'];
        if ($request->filled('submitted_from')) {
            $endDate[] = 'after_or_equal:submitted_from';
        }
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(Food::STATUSES)],
            'category_id' => ['nullable', 'integer', 'exists:food_categories,category_id'],
            'submitted_from' => ['nullable', 'date_format:Y-m-d'],
            'submitted_to' => $endDate,
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $donor = $this->donor($id);
        $foods = $donor->foods()->with('category');
        if (isset($filters['status'])) {
            $foods->currentStatus($filters['status'], now());
        }
        if (isset($filters['category_id'])) {
            $foods->where('category_id', $filters['category_id']);
        }
        if (isset($filters['submitted_from'])) {
            $foods->where('created_at', '>=', Carbon::parse($filters['submitted_from'], 'UTC')->startOfDay());
        }
        if (isset($filters['submitted_to'])) {
            $foods->where('created_at', '<', Carbon::parse($filters['submitted_to'], 'UTC')->addDay()->startOfDay());
        }
        $direction = ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc';
        $page = $foods->orderBy('created_at', $direction)->orderBy('id', $direction)->paginate(15)->through(function (Food $food) use ($donor) {
            return (new FoodResource($food->setRelation('restaurant', $donor)))->resolve();
        });

        return $this->privateJson($page->toArray() + [
            'categories' => FoodCategory::orderBy('category_id')->get(['category_id', 'category_name', 'category_name_ar']),
            'statuses' => Food::STATUSES,
        ]);
    }

    private function statistics(User $donor): array
    {
        $counts = $donor->foods()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $activeCounts = $donor->foods()->whereIn('status', Food::LIVE)->unexpired(now())
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $quantities = $donor->foods()->whereNotNull('unit')->whereNotNull('original_quantity')
            ->selectRaw('unit, COUNT(*) AS total, ROUND(SUM(original_quantity), 3) AS original_quantity, ROUND(SUM(remaining_quantity), 3) AS remaining_quantity')
            ->groupBy('unit')->orderBy('unit')->get();

        return [
            'total' => (int) $counts->sum(),
            'active' => (int) $activeCounts->sum(),
            'available' => (int) ($activeCounts['available'] ?? 0),
            'reserved' => (int) ($activeCounts['reserved'] ?? 0),
            'completed' => (int) ($counts['completed'] ?? 0),
            'unmeasured' => (int) $counts->sum() - (int) $quantities->sum('total'),
            'quantities' => $quantities->map(fn (Food $quantity) => $quantity->only(['unit', 'original_quantity', 'remaining_quantity'])),
        ];
    }

    public function download(Request $request, int $id, string $document, DonorOrganizationService $organizations)
    {
        $data = $request->validate(['version' => ['sometimes', 'integer', 'min:1']]);
        $organization = $this->donor($id)->donorOrganization;
        if (isset($data['version'])) {
            abort_unless($organization?->workflow_version === (int) $data['version'], 409, 'The registration has changed.');
        }

        return $organizations->download($organization, $document);
    }

    public function review(Request $request, int $id, DonorOrganizationService $organizations)
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['required_if:decision,reject', 'nullable', 'string', 'max:1000'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        return $this->transition($id, (int) $data['version'], function (DonorOrganization $organization) use ($data, $request, $organizations) {
            abort_unless($organization->review_status === DonorOrganization::PENDING, 409, 'Only a pending registration can be reviewed.');
            $approved = $data['decision'] === 'approve';
            if ($approved) {
                $errors = [];
                if (blank($organization->address)) {
                    $errors['address'] = 'The donor must submit the organization address before approval.';
                }
                if (in_array(false, $organizations->documents($organization), true)) {
                    $errors['documents'] = 'All three documents must be available before approval.';
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
            }

            $organization->review_status = $approved ? DonorOrganization::APPROVED : DonorOrganization::REJECTED;
            $organization->is_active = $approved;
            $organization->status_reason = $approved ? null : $data['reason'];
            $organization->reviewed_by = $request->user()->id;
            $organization->reviewed_at = now();

            return $organization->review_status;
        });
    }

    public function activation(Request $request, int $id)
    {
        $data = $request->validate([
            'active' => ['required', 'boolean'],
            'reason' => [Rule::requiredIf(!$request->boolean('active')), 'nullable', 'string', 'max:1000'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $active = (bool) $data['active'];

        return $this->transition($id, (int) $data['version'], function (DonorOrganization $organization) use ($active, $data) {
            abort_unless($organization->review_status === DonorOrganization::APPROVED, 409, 'Administrator approval is required before activation.');
            abort_unless($organization->is_active !== $active,
                409, 'This activation change is unavailable for the current status.');

            $organization->is_active = $active;
            $organization->status_reason = $active ? null : $data['reason'];

            return $active ? 'reactivated' : 'deactivated';
        });
    }

    private function transition(int $id, int $version, Closure $apply)
    {
        [$donor, $event, $reason, $registration] = DB::transaction(function () use ($id, $version, $apply) {
            $donor = User::where('role', 'restaurant')->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($donor->is_deleted, 409, 'This donor account is disabled.');
            $organization = $donor->donorOrganization()->firstOrFail();
            abort_unless($organization->workflow_version === $version, 409, 'The registration has changed. Reload its details.');

            $event = $apply($organization);
            ++$organization->workflow_version;
            $organization->save();
            $donor->touch();
            $donor->tokens()->delete();

            return [$donor->fresh(), $event, $organization->status_reason, DonorOrganization::registration($organization)];
        });

        app(NotificationDispatcher::class)->send(
            $donor,
            new DonorStatusNotification($event, $reason),
            allowInactive: true,
        );

        return $this->privateJson(['registration' => $registration]);
    }

    private function donor(int $id): User
    {
        return User::where('role', 'restaurant')->with('donorOrganization')->findOrFail($id);
    }

    private function summary(User $donor): array
    {
        $organization = $donor->donorOrganization;
        $registration = DonorOrganization::registration($organization);
        if ($donor->is_deleted) {
            $registration['is_active'] = false;
            $registration['can_submit'] = false;
        }

        return [
            'id' => $donor->id,
            'account_name' => $donor->full_name,
            'organization_name' => $organization?->org_name,
            'business_activity' => $organization?->donor_type,
            'responsible_name' => $organization?->contact_person,
            'phone' => $organization?->phone_number ?? $donor->phone,
            'address' => $organization?->address,
            'created_at' => $donor->created_at?->toIso8601String(),
            'account_updated_at' => $donor->updated_at?->toIso8601String(),
            'information_updated_at' => $organization?->updated_at?->toIso8601String(),
            'is_deleted' => (bool) $donor->is_deleted,
            'registration' => $registration,
        ];
    }

    private function privateJson(mixed $data)
    {
        return response()->json($data, headers: ['Cache-Control' => 'private, no-store']);
    }
}
