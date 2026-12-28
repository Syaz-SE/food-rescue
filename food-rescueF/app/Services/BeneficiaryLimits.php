<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\FoodRequest;
use App\Support\DonationQuantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BeneficiaryLimits
{
    public function defaults(): array
    {
        return DB::table('beneficiary_daily_limits')->orderBy('beneficiary_type')->pluck('daily_limit', 'beneficiary_type')->all();
    }

    public function describe(?Beneficiary $profile): array
    {
        $type = $profile?->beneficiary_type ?? Beneficiary::INDIVIDUAL;
        $default = $this->defaults()[$type] ?? null;

        return [
            'beneficiary_type' => $type,
            'default_limit' => $default,
            'override_limit' => $profile?->daily_limit,
            'effective_limit' => $profile?->daily_limit ?? $default,
        ];
    }

    public function summary(int $userId, ?Beneficiary $profile, ?Carbon $at = null): array
    {
        $at ??= now();
        $info = $this->describe($profile);
        $consumed = $this->consumedToday($userId, $at);
        $effective = $info['effective_limit'];
        $remaining = $effective === null ? null : max(0, (int) floor($effective - $consumed));
        $nextReset = $at->copy()->utc()->startOfDay()->addDay();

        return $info + [
            'consumed_today' => $consumed,
            'consumed_meal_equivalents_today' => $this->consumedMealEquivalentsToday($userId, $at),
            'remaining_today' => $remaining,
            'unit' => 'meal',
            'resets_at' => $nextReset->toIso8601String(),
        ];
    }

    public function consumedMealEquivalentsToday(int $userId, ?Carbon $at = null): float
    {
        $start = ($at ?? now())->copy()->utc()->startOfDay();
        $rows = FoodRequest::query()
            ->where('beneficiary_id', $userId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->copy()->addDay())
            ->get(['status', 'unit', 'requested_quantity', 'received_quantity']);

        $total = 0.0;
        foreach ($rows as $row) {
            $qty = in_array($row->status, ['pending', 'accepted', 'in_progress'], true)
                ? ($row->requested_quantity !== null ? (float) $row->requested_quantity : 0.0)
                : ($row->received_quantity !== null ? (float) $row->received_quantity : 0.0);
            if ($qty <= 0) {
                continue;
            }
            $eq = DonationQuantity::mealEquivalent($qty, $row->unit);
            $total += $eq ?? $qty;
        }

        return round($total, 3);
    }

    public function check(int $userId, ?Beneficiary $profile, int $meals, Carbon $at): void
    {
        $type = $profile?->beneficiary_type ?? Beneficiary::INDIVIDUAL;
        $limit = $profile?->daily_limit ?? DB::table('beneficiary_daily_limits')
            ->where('beneficiary_type', $type)->sharedLock()->value('daily_limit');
        if ($limit === null) {
            return;
        }

        $used = $this->consumedToday($userId, $at);
        $remaining = max(0, (int) floor($limit - $used));
        if ($meals > $remaining) {
            throw ValidationException::withMessages([
                'requested_quantity' => "Daily meal limit reached. Remaining eligible meals: {$remaining}.",
            ]);
        }
    }

    public function consumedToday(int $userId, ?Carbon $at = null): float
    {
        $start = ($at ?? now())->copy()->utc()->startOfDay();

        return (float) FoodRequest::query()
            ->where('beneficiary_id', $userId)
            ->where('requests.unit', 'meal')
            ->where('requests.created_at', '>=', $start)
            ->where('requests.created_at', '<', $start->copy()->addDay())
            ->selectRaw("COALESCE(SUM(CASE
                WHEN requests.status IN ('pending','accepted','in_progress')
                THEN requests.requested_quantity ELSE COALESCE(requests.received_quantity, 0) END), 0) AS used")
            ->value('used');
    }

    public function audit(string $type, ?int $beneficiaryId, ?int $old, ?int $new, int $actorId): void
    {
        if ($old !== $new) {
            DB::table('beneficiary_limit_changes')->insert([
                'beneficiary_id' => $beneficiaryId,
                'beneficiary_type' => $type,
                'admin_id' => $actorId,
                'previous_limit' => $old,
                'new_limit' => $new,
                'created_at' => now(),
            ]);
        }
    }
}
