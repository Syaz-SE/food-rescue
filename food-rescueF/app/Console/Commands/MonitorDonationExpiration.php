<?php

namespace App\Console\Commands;

use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
use App\Notifications\DonationExpirationNotification;
use App\Services\FoodAllocations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MonitorDonationExpiration extends Command
{
    protected $signature = 'donations:monitor-expiration';

    protected $description = 'Notify administrators and close unfulfilled reservations when donations expire';

    public function handle(FoodAllocations $allocations): int
    {
        $at = now();
        $admins = User::where('role', 'admin')->where('is_deleted', false)->get();
        if ($admins->isEmpty()) {
            return self::SUCCESS;
        }

        Food::query()->where('expiry_datetime', '<=', $at->copy()->addHours(24))
            ->whereNotExists(function ($events) use ($at) {
                $events->selectRaw('1')->from('donation_expiration_events')
                    ->whereColumn('food_id', 'foods.id')->whereColumn('expiry_version', 'foods.expiry_version')
                    ->whereRaw("donation_expiration_events.condition = CASE WHEN foods.expiry_datetime <= ? THEN 'expired' ELSE 'near_expiration' END", [$at]);
            })->select('id')->chunkById(200, function ($candidates) use ($at, $admins, $allocations) {
                foreach ($candidates as $candidate) {
                    DB::transaction(function () use ($candidate, $at, $admins, $allocations) {
                        $food = Food::lockForUpdate()->find($candidate->id);
                        if (!$food) {
                            return;
                        }
                        $condition = $food->expirationCondition($at);
                        if (!in_array($condition, ['near_expiration', 'expired'], true)) {
                            return;
                        }
                        $key = ['food_id' => $food->id, 'expiry_version' => $food->expiry_version, 'condition' => $condition];
                        if (DB::table('donation_expiration_events')->where($key)->exists()) {
                            return;
                        }
                        if ($condition === 'expired' && in_array($food->status, Food::LIVE, true)) {
                            $active = $food->requests()->whereIn('status', ['pending', ...FoodRequest::RESERVED])->lockForUpdate()->get();
                            foreach ($active as $benefit) {
                                $allocations->cancel($food, $benefit);
                            }
                        }
                        DB::table('donation_expiration_events')->insert($key + ['created_at' => $at]);
                        $food->load(['restaurant' => fn ($user) => $user->withTrashed(), 'donorOrganization']);
                        foreach ($admins as $admin) {
                            $admin->notify(new DonationExpirationNotification($food, $condition, 'admin'));
                        }
                        if ($food->restaurant && !$food->restaurant->is_deleted && !$food->restaurant->trashed()) {
                            $food->restaurant->notify(new DonationExpirationNotification($food, $condition, 'restaurant'));
                        }
                    }, 3);
                }
            });

        return self::SUCCESS;
    }
}
