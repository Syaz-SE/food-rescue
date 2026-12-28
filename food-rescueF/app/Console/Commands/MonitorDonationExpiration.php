<?php

namespace App\Console\Commands;

use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Notifications\DonationExpirationNotification;
use App\Services\FoodAllocations;
use App\Services\NotificationDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MonitorDonationExpiration extends Command
{
    protected $signature = 'donations:monitor-expiration';

    protected $description = 'Notify administrators, donors, and affected parties and close unfulfilled reservations when donations approach or reach expiration';

    public function handle(FoodAllocations $allocations, NotificationDispatcher $dispatcher): int
    {
        $at = now();
        $nearHours = (int) config('notifications.near_expiration_hours', 24);

        Food::query()
            ->whereNotNull('expiry_datetime')
            ->where('expiry_datetime', '<=', $at->copy()->addHours($nearHours))
            ->whereNotExists(function ($events) use ($at) {
                $events->selectRaw('1')->from('donation_expiration_events')
                    ->whereColumn('food_id', 'foods.id')
                    ->whereColumn('expiry_version', 'foods.expiry_version')
                    ->whereRaw("donation_expiration_events.condition = CASE WHEN foods.expiry_datetime <= ? THEN 'expired' ELSE 'near_expiration' END", [$at]);
            })
            ->select('id')
            ->chunkById(200, function ($candidates) use ($at, $allocations, $dispatcher) {
                foreach ($candidates as $candidate) {
                    $outcome = DB::transaction(function () use ($candidate, $at, $allocations) {
                        $food = Food::lockForUpdate()->find($candidate->id);
                        if (!$food) {
                            return null;
                        }
                        $condition = $food->expirationCondition($at);
                        if (!in_array($condition, ['near_expiration', 'expired'], true)) {
                            return null;
                        }
                        $key = ['food_id' => $food->id, 'expiry_version' => $food->expiry_version, 'condition' => $condition];
                        if (DB::table('donation_expiration_events')->where($key)->exists()) {
                            return null;
                        }

                        $affectedBeneficiaries = collect();
                        $affectedVolunteers = collect();

                        if ($condition === 'expired' && in_array($food->status, Food::LIVE, true)) {
                            $active = $food->requests()
                                ->whereIn('status', ['pending', ...FoodRequest::RESERVED])
                                ->with(['beneficiary', 'deliveries.volunteer'])
                                ->lockForUpdate()
                                ->get();
                            foreach ($active as $benefit) {
                                if ($benefit->beneficiary) {
                                    $affectedBeneficiaries->push($benefit->beneficiary);
                                }
                                foreach ($benefit->deliveries as $del) {
                                    if ($del->volunteer && in_array($del->status, Delivery::ACTIVE_STATUSES, true)) {
                                        $affectedVolunteers->push($del->volunteer);
                                    }
                                }
                                $allocations->cancel($food, $benefit);
                            }
                        }

                        DB::table('donation_expiration_events')->insert($key + ['created_at' => $at]);
                        $food->load(['restaurant' => fn ($user) => $user->withTrashed(), 'donorOrganization']);

                        return [
                            'food' => $food,
                            'condition' => $condition,
                            'beneficiaries' => $affectedBeneficiaries->unique('id')->values(),
                            'volunteers' => $affectedVolunteers->unique('id')->values(),
                        ];
                    }, 3);

                    if ($outcome === null) {
                        continue;
                    }

                    /** @var Food $food */
                    $food = $outcome['food'];
                    $condition = $outcome['condition'];

                    // 6.6 A: Notify administrators (deduplicated per food_id + expiry_version + condition).
                    $dispatcher->sendToAdmins(
                        new DonationExpirationNotification($food, $condition, 'admin'),
                    );

                    // 6.3 #5: Notify the donor when their donation approaches or reaches expiration.
                    if ($food->restaurant && !$food->restaurant->is_deleted && !$food->restaurant->trashed()) {
                        $dispatcher->send(
                            $food->restaurant,
                            new DonationExpirationNotification($food, $condition, 'restaurant'),
                        );
                    }

                    // 6.2 & 6.4: On expiration, notify beneficiaries and volunteers whose active requests/deliveries were closed.
                    if ($condition === 'expired') {
                        if ($outcome['beneficiaries']->isNotEmpty()) {
                            $dispatcher->send(
                                $outcome['beneficiaries'],
                                new DonationExpirationNotification($food, 'expired', 'beneficiary'),
                            );
                        }
                        if ($outcome['volunteers']->isNotEmpty()) {
                            $dispatcher->send(
                                $outcome['volunteers'],
                                new DonationExpirationNotification($food, 'expired', 'volunteer'),
                            );
                        }
                    }
                }
            });

        return self::SUCCESS;
    }
}
