<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FoodResource;
use App\Models\Delivery;
use App\Models\DualConfirmationConflictLog;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\MatchingRecommendation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class AdminReportController extends Controller
{
    public const REPORT_TYPES = [
        'donations',
        'requests',
        'matching',
        'users',
        'pickups',
        'deliveries',
        'conflicts',
        'volunteer_performance',
    ];

    public function comprehensiveStats(Request $request)
    {
        $params = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => $request->filled('from') ? ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'] : ['nullable', 'date_format:Y-m-d'],
        ]);
        $from = isset($params['from']) ? Carbon::parse($params['from'], 'UTC')->startOfDay() : null;
        $to = isset($params['to']) ? Carbon::parse($params['to'], 'UTC')->addDay()->startOfDay() : null;

        $now = now();
        $foods = $this->applyDateRange(Food::query(), $from, $to)->get();
        $donationCounts = [
            'total' => $foods->count(),
            'available' => 0,
            'partially_reserved' => 0,
            'reserved' => 0,
            'partially_received' => 0,
            'completed' => 0,
            'cancelled' => 0,
            'expired' => 0,
            'near_expiration' => 0,
        ];
        $rescuedMeals = 0.0;
        $expiredMeals = 0.0;
        foreach ($foods as $food) {
            $effective = $food->currentStatus($now);
            if (array_key_exists($effective, $donationCounts)) {
                $donationCounts[$effective]++;
            }
            if ($food->expirationCondition($now) === 'near_expiration' && in_array($food->status, Food::LIVE, true)) {
                $donationCounts['near_expiration']++;
            }
            $deliveredQty = (float) ($food->received_quantity ?? 0);
            if ($deliveredQty > 0) {
                $rescuedMeals += $food->equivalentMeals($deliveredQty) ?? 0;
            }
            if ($effective === 'expired') {
                $unrescuedQty = max(0.0, (float) ($food->original_quantity ?? 0) - $deliveredQty - (float) $food->cancelled_quantity);
                if ($unrescuedQty > 0) {
                    $expiredMeals += $food->equivalentMeals($unrescuedQty) ?? 0;
                }
            }
        }

        $totalsByUnit = $foods->whereNotNull('unit')->groupBy('unit')->map(function ($group) use ($now) {
            $open = $group->filter(fn (Food $food) => in_array($food->currentStatus($now), Food::OPEN, true));

            return [
                'original_quantity' => round($group->sum('original_quantity'), 3),
                'remaining_quantity' => round($open->sum('remaining_quantity'), 3),
                'reserved_quantity' => round($group->sum('reserved_quantity'), 3),
                'collected_quantity' => round($group->sum('collected_quantity'), 3),
                'delivered_quantity' => round($group->sum('received_quantity'), 3),
                'cancelled_quantity' => round($group->sum('cancelled_quantity'), 3),
            ];
        });
        $quantityTotals = [
            'by_unit' => $totalsByUnit,
            'meal_equivalent_total' => round($foods->sum(fn (Food $food) => $food->equivalentMeals($food->original_quantity)), 3),
        ] + ($totalsByUnit->count() === 1 ? $totalsByUnit->first() : []);

        $reqQuery = $this->applyDateRange(FoodRequest::query(), $from, $to);
        $reqByStatus = (clone $reqQuery)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $delByStatus = $this->applyDateRange(Delivery::query(), $from, $to)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $rescuedTotal = round($rescuedMeals, 3);
        $expiredTotal = round($expiredMeals, 3);
        $rescueDenom = $rescuedTotal + $expiredTotal;

        return response()->json([
            'from' => $params['from'] ?? null,
            'to' => $params['to'] ?? null,
            'donations' => $donationCounts,
            'quantities' => $quantityTotals,
            'rescued_vs_expired' => [
                'rescued_meals' => $rescuedTotal,
                'expired_meals' => $expiredTotal,
                'rescue_rate_pct' => $rescueDenom > 0 ? round(($rescuedTotal / $rescueDenom) * 100, 1) : 0.0,
                'completed_donations' => $donationCounts['completed'],
                'expired_donations' => $donationCounts['expired'],
            ],
            'requests' => [
                'total' => (int) $reqByStatus->sum(),
                'pending' => (int) ($reqByStatus['pending'] ?? 0),
                'accepted' => (int) ($reqByStatus['accepted'] ?? 0),
                'in_progress' => (int) ($reqByStatus['in_progress'] ?? 0),
                'completed' => (int) ($reqByStatus['completed'] ?? 0),
                'rejected' => (int) ($reqByStatus['rejected'] ?? 0),
                'cancelled' => (int) ($reqByStatus['cancelled'] ?? 0),
                'auto_approved' => (clone $reqQuery)->where('auto_approved', true)->count(),
                'open_conflicts' => (clone $reqQuery)->where('conflict_status', 'open')->count(),
            ],
            'deliveries' => [
                'total' => (int) $delByStatus->sum(),
                'awaiting_acceptance' => (int) ($delByStatus['awaiting_acceptance'] ?? 0),
                'on_the_way' => (int) ($delByStatus['on_the_way'] ?? 0),
                'picked_up' => (int) ($delByStatus['picked_up'] ?? 0),
                'in_delivery' => (int) ($delByStatus['in_delivery'] ?? 0),
                'delivered' => (int) ($delByStatus['delivered'] ?? 0),
                'declined' => (int) ($delByStatus['declined'] ?? 0),
            ],
        ]);
    }

    public function expiringFoods(Request $request)
    {
        $data = $request->validate([
            'condition' => ['nullable', Rule::in(['all', 'near_expiration', 'expired'])],
        ]);
        $at = now();
        $request->attributes->set('monitoring_time', $at);
        $condition = $data['condition'] ?? 'all';

        $query = Food::with(['category', 'restaurant', 'donorOrganization'])
            ->whereNotNull('expiry_datetime')
            ->whereNotIn('status', ['completed', 'cancelled']);

        if ($condition === 'near_expiration') {
            $query->expiration('near_expiration', $at);
        } elseif ($condition === 'expired') {
            $query->expiration('expired', $at);
        } else {
            $query->where('expiry_datetime', '<=', $at->copy()->addHours((int) config('notifications.near_expiration_hours', 24)));
        }

        $items = $query->orderBy('expiry_datetime', 'asc')->get();

        return response()->json([
            'server_time' => $at->toIso8601String(),
            'data' => FoodResource::collection($items)->resolve($request),
        ]);
    }

    public function report(Request $request, string $type)
    {
        abort_unless(in_array($type, self::REPORT_TYPES, true), 404, 'Unknown report type.');

        $params = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => $request->filled('from') ? ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'] : ['nullable', 'date_format:Y-m-d'],
            'format' => ['nullable', Rule::in(['json', 'csv'])],
        ]);

        $from = isset($params['from']) ? Carbon::parse($params['from'], 'UTC')->startOfDay() : null;
        $to = isset($params['to']) ? Carbon::parse($params['to'], 'UTC')->addDay()->startOfDay() : null;

        [$headers, $rows] = match ($type) {
            'donations' => $this->donationsReport($from, $to),
            'requests' => $this->requestsReport($from, $to),
            'matching' => $this->matchingReport($from, $to),
            'users' => $this->usersReport($from, $to),
            'pickups' => $this->pickupsReport($from, $to),
            'deliveries' => $this->deliveriesReport($from, $to),
            'conflicts' => $this->conflictsReport($from, $to),
            'volunteer_performance' => $this->volunteerPerformanceReport($from, $to),
        };

        if (($params['format'] ?? 'json') === 'csv') {
            return response()->streamDownload(function () use ($headers, $rows) {
                $out = fopen('php://output', 'w');
                // UTF-8 BOM for proper Arabic rendering in spreadsheet applications
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $headers);
                foreach ($rows as $row) {
                    fputcsv($out, array_map(fn ($key) => $this->sanitizeCsvCell($row[$key] ?? ''), $headers));
                }
                fclose($out);
            }, "ekkram-report-{$type}-" . now()->format('Ymd-His') . '.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return response()->json([
            'report_type' => $type,
            'generated_at' => now()->toIso8601String(),
            'from' => $params['from'] ?? null,
            'to' => $params['to'] ?? null,
            'columns' => $headers,
            'count' => count($rows),
            'rows' => $rows,
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function applyDateRange($query, ?Carbon $from, ?Carbon $to, string $column = 'created_at')
    {
        if ($from) {
            $query->where($column, '>=', $from);
        }
        if ($to) {
            $query->where($column, '<', $to);
        }

        return $query;
    }

    private function donationsReport(?Carbon $from, ?Carbon $to): array
    {
        $headers = ['id', 'title', 'donor', 'category', 'original_quantity', 'cancelled_quantity', 'remaining_quantity', 'reserved_quantity', 'collected_quantity', 'delivered_quantity', 'meal_equivalent', 'unit', 'status', 'expiry_datetime', 'created_at'];
        $rows = $this->applyDateRange(Food::with(['restaurant', 'donorOrganization', 'category']), $from, $to)
            ->latest()->get()
            ->map(fn (Food $f) => [
                'id' => $f->id,
                'title' => $f->title,
                'donor' => $f->donorOrganization?->org_name ?? $f->restaurant?->full_name,
                'category' => $f->category?->category_name,
                'original_quantity' => $f->original_quantity,
                'cancelled_quantity' => $f->cancelled_quantity,
                'remaining_quantity' => $f->remaining_quantity,
                'reserved_quantity' => $f->reserved_quantity,
                'collected_quantity' => $f->collected_quantity,
                'delivered_quantity' => $f->received_quantity,
                'meal_equivalent' => $f->equivalentMeals($f->original_quantity),
                'unit' => $f->unit,
                'status' => $f->currentStatus(now()),
                'expiry_datetime' => $f->expiry_datetime?->toIso8601String(),
                'created_at' => $f->created_at?->toIso8601String(),
            ])->all();

        return [$headers, $rows];
    }

    private function requestsReport(?Carbon $from, ?Carbon $to): array
    {
        $headers = ['id', 'food_id', 'food_title', 'beneficiary', 'beneficiary_type', 'type', 'requested_quantity', 'received_quantity', 'unit', 'status', 'auto_approved', 'dual_confirmation_status', 'rejection_reason', 'created_at'];
        $rows = $this->applyDateRange(FoodRequest::with(['food', 'beneficiary']), $from, $to)
            ->latest()->get()
            ->map(fn (FoodRequest $r) => [
                'id' => $r->id,
                'food_id' => $r->food_id,
                'food_title' => $r->food?->title,
                'beneficiary' => $r->beneficiary?->full_name,
                'beneficiary_type' => $r->beneficiary_type,
                'type' => $r->type,
                'requested_quantity' => $r->requested_quantity,
                'received_quantity' => $r->received_quantity,
                'unit' => $r->unit,
                'status' => $r->status,
                'auto_approved' => $r->auto_approved ? 'yes' : 'no',
                'dual_confirmation_status' => $r->dualConfirmationStatus(),
                'rejection_reason' => $r->rejection_reason,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->all();

        return [$headers, $rows];
    }

    private function matchingReport(?Carbon $from, ?Carbon $to): array
    {
        $headers = ['id', 'food_id', 'food_title', 'request_id', 'beneficiary', 'score', 'rank', 'is_top_candidate', 'status', 'auto_approved', 'decision_reason', 'decided_at', 'created_at'];
        $rows = $this->applyDateRange(MatchingRecommendation::with(['food', 'beneficiary', 'request']), $from, $to)
            ->latest()->get()
            ->map(fn (MatchingRecommendation $m) => [
                'id' => $m->id,
                'food_id' => $m->food_id,
                'food_title' => $m->food?->title,
                'request_id' => $m->request_id,
                'beneficiary' => $m->beneficiary?->full_name,
                'score' => $m->score,
                'rank' => $m->rank,
                'is_top_candidate' => $m->is_top_candidate ? 'yes' : 'no',
                'status' => $m->status,
                'auto_approved' => ($m->status === 'auto_approved' || $m->request?->auto_approved) ? 'yes' : 'no',
                'decision_reason' => $m->decision_reason,
                'decided_at' => $m->decided_at?->toIso8601String(),
                'created_at' => $m->created_at?->toIso8601String(),
            ])->all();

        return [$headers, $rows];
    }

    private function usersReport(?Carbon $from, ?Carbon $to): array
    {
        $headers = ['id', 'full_name', 'phone', 'email', 'role', 'address', 'is_deleted', 'terms_version', 'created_at'];
        $rows = $this->applyDateRange(User::withTrashed(), $from, $to)
            ->latest()->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'full_name' => $u->full_name,
                'phone' => $u->phone,
                'email' => $u->email,
                'role' => $u->role,
                'address' => $u->address,
                'is_deleted' => ($u->is_deleted || $u->trashed()) ? 'yes' : 'no',
                'terms_version' => $u->terms_version,
                'created_at' => $u->created_at?->toIso8601String(),
            ])->all();

        return [$headers, $rows];
    }

    private function pickupsReport(?Carbon $from, ?Carbon $to): array
    {
        $headers = ['request_id', 'food_id', 'food_title', 'donor', 'collection_method', 'requested_quantity', 'donor_confirmed_at', 'volunteer_confirmed_pickup_at', 'status', 'created_at'];
        $rows = $this->applyDateRange(
            FoodRequest::with(['food.restaurant', 'delivery'])->where(function ($q) {
                $q->whereNotNull('donor_confirmed_at')
                    ->orWhereNotNull('volunteer_confirmed_pickup_at')
                    ->orWhere('status', 'completed');
            }),
            $from,
            $to
        )->latest()->get()->map(fn (FoodRequest $r) => [
            'request_id' => $r->id,
            'food_id' => $r->food_id,
            'food_title' => $r->food?->title,
            'donor' => $r->food?->restaurant?->full_name,
            'collection_method' => $r->type,
            'requested_quantity' => $r->requested_quantity,
            'donor_confirmed_at' => $r->donor_confirmed_at?->toIso8601String(),
            'volunteer_confirmed_pickup_at' => $r->volunteer_confirmed_pickup_at?->toIso8601String(),
            'status' => $r->status,
            'created_at' => $r->created_at?->toIso8601String(),
        ])->all();

        return [$headers, $rows];
    }

    private function deliveriesReport(?Carbon $from, ?Carbon $to): array
    {
        $headers = ['delivery_id', 'request_id', 'food_title', 'volunteer', 'beneficiary', 'status', 'assigned_at', 'accepted_at', 'picked_up_at', 'delivered_at', 'declined_at', 'decline_reason'];
        $rows = $this->applyDateRange(Delivery::with(['request.food', 'request.beneficiary', 'volunteer']), $from, $to)
            ->latest()->get()
            ->map(fn (Delivery $d) => [
                'delivery_id' => $d->id,
                'request_id' => $d->request_id,
                'food_title' => $d->request?->food?->title,
                'volunteer' => $d->volunteer?->full_name,
                'beneficiary' => $d->request?->beneficiary?->full_name,
                'status' => $d->status,
                'assigned_at' => $d->assigned_at?->toIso8601String(),
                'accepted_at' => $d->accepted_at?->toIso8601String(),
                'picked_up_at' => $d->picked_up_at?->toIso8601String(),
                'delivered_at' => $d->delivered_at?->toIso8601String(),
                'declined_at' => $d->declined_at?->toIso8601String(),
                'decline_reason' => $d->decline_reason,
            ])->all();

        return [$headers, $rows];
    }

    private function conflictsReport(?Carbon $from, ?Carbon $to): array
    {
        $headers = ['id', 'request_id', 'conflict_type', 'previous_status', 'resolved_status', 'reason', 'admin', 'created_at'];
        $rows = $this->applyDateRange(DualConfirmationConflictLog::with('admin'), $from, $to)
            ->latest('id')->get()
            ->map(fn (DualConfirmationConflictLog $c) => [
                'id' => $c->id,
                'request_id' => $c->request_id,
                'conflict_type' => $c->conflict_type,
                'previous_status' => $c->previous_status,
                'resolved_status' => $c->resolved_status,
                'reason' => $c->reason,
                'admin' => $c->admin?->full_name,
                'created_at' => $c->created_at?->toIso8601String(),
            ])->all();

        return [$headers, $rows];
    }

    private function sanitizeCsvCell(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $str = (string) $value;
        // Neutralize spreadsheet formula injection while preserving valid phone numbers (+967...) and plain numbers (-10.5).
        if (preg_match('/\A[=@\t\r]/', $str) === 1) {
            return "'" . $str;
        }
        if (preg_match('/\A[+-]/', $str) === 1 && preg_match('/\A\+?[0-9]{7,15}\z/', $str) !== 1 && !is_numeric($str)) {
            return "'" . $str;
        }

        return $str;
    }

    private function volunteerPerformanceReport(?Carbon $from, ?Carbon $to): array
    {
        $headers = ['volunteer_id', 'full_name', 'phone', 'availability_status', 'active_assignments', 'completed_tasks', 'declined_tasks', 'acceptance_rate_pct', 'avg_delivery_minutes'];
        $volunteers = User::where('role', 'volunteer')->with('volunteer')->get();
        $volunteerIds = $volunteers->pluck('id')->all();
        $deliveriesByVolunteer = empty($volunteerIds)
            ? collect()
            : $this->applyDateRange(Delivery::whereIn('volunteer_id', $volunteerIds), $from, $to)
                ->get()
                ->groupBy('volunteer_id');
        $rows = [];
        foreach ($volunteers as $vol) {
            $deliveries = $deliveriesByVolunteer->get($vol->id, collect());
            $active = $deliveries->whereIn('status', Delivery::ACTIVE_STATUSES)->count();
            $completed = $deliveries->where('status', 'delivered');
            $declined = $deliveries->where('status', 'declined')->count();
            $decided = $deliveries->whereNotIn('status', ['awaiting_acceptance'])->count();
            $acceptanceRate = $decided > 0 ? round((($decided - $declined) / $decided) * 100, 1) : 100.0;
            $durations = [];
            foreach ($completed as $d) {
                $start = $d->picked_up_at ?? $d->accepted_at ?? $d->created_at;
                $end = $d->delivered_at ?? $d->updated_at;
                if ($start && $end && $end->greaterThanOrEqualTo($start)) {
                    $durations[] = $start->diffInMinutes($end);
                }
            }
            $rows[] = [
                'volunteer_id' => $vol->id,
                'full_name' => $vol->volunteer?->full_name ?? $vol->full_name,
                'phone' => $vol->volunteer?->phone_number ?? $vol->phone,
                'availability_status' => $vol->volunteer?->availability_status ?? 'available',
                'active_assignments' => $active,
                'completed_tasks' => $completed->count(),
                'declined_tasks' => $declined,
                'acceptance_rate_pct' => $acceptanceRate,
                'avg_delivery_minutes' => count($durations) > 0 ? round(array_sum($durations) / count($durations), 1) : null,
            ];
        }

        return [$headers, $rows];
    }
}
