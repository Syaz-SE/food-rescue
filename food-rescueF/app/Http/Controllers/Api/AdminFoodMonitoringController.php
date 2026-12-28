<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FoodResource;
use App\Http\Resources\RequestResource;
use App\Models\Beneficiary;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\FoodRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminFoodMonitoringController extends Controller
{
    private const EXPIRATION = ['valid', 'near_expiration', 'expired', 'unknown'];
    private const REQUEST_RELATIONS = ['food.category', 'food.restaurant', 'beneficiary', 'delivery.volunteer'];

    public function foods(Request $request)
    {
        $filters = $this->filters($request, [
            'status' => ['nullable', Rule::in(Food::STATUSES)],
            'expiration' => ['nullable', Rule::in(self::EXPIRATION)],
        ]);
        $at = now();
        $request->attributes->set('monitoring_time', $at);
        $query = Food::with($this->foodRelations());
        if (($search = $filters['search'] ?? '') !== '') {
            $term = $this->term($search);
            $query->where(fn (Builder $food) => $food
                ->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])
                ->orWhere(fn (Builder $id) => $this->byId($id, $search))
                ->orWhereHas('restaurant', fn (Builder $user) => $user->withTrashed()->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term]))
                ->orWhereHas('donorOrganization', fn (Builder $org) => $org->whereRaw("LOWER(org_name) LIKE ? ESCAPE '!'", [$term])));
        }
        if (isset($filters['status'])) {
            $query->currentStatus($filters['status'], $at);
        }
        if (isset($filters['expiration'])) {
            $query->expiration($filters['expiration'], $at);
        }
        if (isset($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }
        $this->dateRange($query, $filters);

        return response()->json($query->latest()->orderByDesc('id')->paginate(20)->through(fn (Food $food) => $this->foodRow($food, $request))->toArray() + [
            'categories' => $this->categories(),
            'statuses' => Food::STATUSES,
            'expiration_conditions' => self::EXPIRATION,
            'server_time' => $at->toIso8601String(),
        ]);
    }

    public function food(Request $request, int $id)
    {
        $food = Food::with($this->foodRelations())->findOrFail($id);

        return response()->json($this->foodRow($food, $request) + [
            'expiration_changes' => DB::table('donation_expiration_changes')->where('food_id', $id)->orderByDesc('id')->get()
                ->map(function ($change) {
                    foreach (['previous_expiry', 'new_expiry', 'created_at'] as $field) {
                        $change->{$field} = $change->{$field} === null ? null : Carbon::parse($change->{$field}, 'UTC')->toIso8601String();
                    }

                    return $change;
                }),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function requests(Request $request)
    {
        $filters = $this->filters($request, [
            'status' => ['nullable', Rule::in(FoodRequest::STATUSES)],
            'beneficiary_type' => ['nullable', Rule::in(Beneficiary::TYPES)],
        ]);
        $query = FoodRequest::with($this->requestRelations());
        if (($search = $filters['search'] ?? '') !== '') {
            $term = $this->term($search);
            $query->where(fn (Builder $benefit) => $benefit
                ->where(fn (Builder $id) => $this->byId($id, $search))
                ->orWhereHas('beneficiary', fn (Builder $user) => $user->withTrashed()->where(fn (Builder $name) => $name
                    ->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('beneficiary', fn (Builder $profile) => $profile->whereRaw("LOWER(org_name) LIKE ? ESCAPE '!'", [$term]))))
                ->orWhereHas('food', fn (Builder $food) => $food->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])));
        }
        foreach (['beneficiary_type', 'status'] as $filter) {
            if (isset($filters[$filter])) {
                $query->where($filter, $filters[$filter]);
            }
        }
        if (isset($filters['category_id'])) {
            $query->whereHas('food', fn (Builder $food) => $food->where('category_id', $filters['category_id']));
        }
        $this->dateRange($query, $filters);
        $counts = FoodRequest::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $statistics = array_replace(array_fill_keys(FoodRequest::STATUSES, 0), $counts->map(fn ($count) => (int) $count)->all());

        return response()->json($query->latest()->orderByDesc('id')->paginate(20)->through(fn (FoodRequest $benefit) => $this->requestRow($benefit, $request))->toArray() + [
            'categories' => $this->categories(),
            'statuses' => FoodRequest::STATUSES,
            'beneficiary_types' => Beneficiary::TYPES,
            'statistics' => ['total' => array_sum($statistics)] + $statistics,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function benefit(Request $request, int $id)
    {
        $benefit = FoodRequest::with([...$this->requestRelations(), 'statusHistories.actor'])->findOrFail($id);

        return response()->json($this->requestRow($benefit, $request) + [
            'donation' => $this->foodRow($benefit->food, $request),
            'delivery_updated_at' => $benefit->delivery?->updated_at?->toIso8601String(),
            'status_history' => $benefit->statusHistories->map(fn ($h) => [
                'id' => $h->id,
                'event_type' => $h->event_type,
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'actor_role' => $h->actor_role,
                'actor_name' => $h->actor?->full_name,
                'notes' => $h->notes,
                'metadata' => $h->metadata,
                'created_at' => $h->created_at?->toIso8601String(),
            ])->values(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function foodRelations(): array
    {
        return ['category', 'donorOrganization', 'restaurant' => fn ($user) => $user->withTrashed()];
    }

    private function requestRelations(): array
    {
        return [...self::REQUEST_RELATIONS, 'food.donorOrganization', 'beneficiary.beneficiary',
            'food.restaurant' => fn ($user) => $user->withTrashed(),
            'beneficiary' => fn ($user) => $user->withTrashed()];
    }

    private function foodRow(Food $food, Request $request): array
    {
        return (new FoodResource($food))->resolve($request) + [
            'donor_name' => $food->donorOrganization?->org_name ?? $food->restaurant?->full_name,
        ];
    }

    private function requestRow(FoodRequest $benefit, Request $request): array
    {
        return (new RequestResource($benefit))->resolve($request) + [
            'beneficiary_organization' => $benefit->beneficiary?->beneficiary?->org_name,
        ];
    }

    private function categories()
    {
        return FoodCategory::orderBy('category_id')->get(['category_id', 'category_name', 'category_name_ar']);
    }

    private function filters(Request $request, array $specific): array
    {
        return $request->validate($specific + [
            'search' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:food_categories,category_id'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => $request->filled('from') ? ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'] : ['nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
    }

    private function dateRange(Builder $query, array $filters): void
    {
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'], 'UTC')->startOfDay());
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<', Carbon::parse($filters['to'], 'UTC')->addDay()->startOfDay());
        }
    }

    private function term(string $search): string
    {
        return '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private function byId(Builder $query, string $search): void
    {
        if (ctype_digit($search) && strlen($search) < 19) {
            $query->whereKey((int) $search);
        } else {
            $query->whereRaw('1 = 0');
        }
    }
}
