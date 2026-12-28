<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\FoodRequest;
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

    public function usedToday(int $userId, Carbon $at): float
    {
        $start = $at->copy()->utc()->startOfDay();

        return (float) FoodRequest::query()
            ->where('beneficiary_id', $userId)->where('requests.unit', 'meal')
            ->where('requests.created_at', '>=', $start)->where('requests.created_at', '<', $start->copy()->addDay())
            ->selectRaw("COALESCE(SUM(CASE
                WHEN requests.status IN ('pending','accepted','in_progress')
                THEN requests.requested_quantity ELSE COALESCE(requests.received_quantity, 0) END), 0) AS used")
            ->value('used');
    }

    public function usageSummary(int $userId, ?Beneficiary $profile, Carbon $at): array
    {
        $summary = $this->describe($profile);
        $used = (int) round($this->usedToday($userId, $at));
        $effective = $summary['effective_limit'];

        return $summary + [
            'used_today' => $used,
            'remaining_today' => $effective === null ? null : max(0, (int) floor($effective - $used)),
        ];
    }

    public function check(int $userId, ?Beneficiary $profile, int $meals, Carbon $at): void
    {
        $type = $profile?->beneficiary_type ?? Beneficiary::INDIVIDUAL;
        $limit = $profile?->daily_limit ?? DB::table('beneficiary_daily_limits')
            ->where('beneficiary_type', $type)->sharedLock()->value('daily_limit');
        if ($limit === null) {
            return;
        }

        $used = $this->usedToday($userId, $at);
        $remaining = max(0, (int) floor($limit - $used));
        if ($meals > $remaining) {
            throw ValidationException::withMessages([
                'requested_quantity' => "Daily meal limit reached. Remaining eligible meals: {$remaining}.",
            ]);
        }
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
