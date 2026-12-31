<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
use App\Notifications\DonationCancelledNotification;
use Illuminate\Validation\ValidationException;

class FoodAllocations
{
    public function ensureAvailable(Food $food, ?float $quantity): void
    {
        abort_unless(in_array($food->currentStatus(now()), Food::OPEN, true)
            && ($quantity === null || $quantity <= (float) $food->remaining_quantity), 400, 'The requested food quantity is not available.');
    }

    public function reserve(Food $food, FoodRequest $request): void
    {
        abort_unless($request->food_id === $food->id && $request->status === 'pending', 409, 'Only a pending request for this donation can be reserved.');
        $quantity = $request->unreceived();
        abort_if(($food->original_quantity !== null && $quantity === null) || ($quantity !== null && $quantity <= 0), 409, 'Invalid reservation quantity.');
        $this->ensureAvailable($food, $quantity);
        $this->adjust($food, $quantity, 0);
        $request->update(['status' => 'accepted']);
    }

    public function cancel(Food $food, FoodRequest $request, bool $expired = false): void
    {
        $inTransit = in_array($request->delivery?->status, ['picked_up', 'in_delivery', 'delivered'], true);
        abort_if($inTransit && (!$expired || $food->expirationCondition(now()) !== 'expired'), 409, 'Collected food cannot be released.');
        if ($inTransit && $request->unreceived() !== null) {
            // Quarantine expired food already in transit instead of restoring it to available stock.
            $food->cancelled_quantity = round((float) $food->cancelled_quantity + $request->unreceived(), 3);
        }
        if (in_array($request->status, FoodRequest::RESERVED, true)) {
            $this->adjust($food, $request->unreceived() === null ? null : -$request->unreceived(), 0);
        }
        if ($expired && in_array($food->status, ['completed', 'cancelled'], true)) {
            $food->update(['status' => 'expired']);
        }
        $request->update(['status' => 'cancelled'] + ($request->conflict_status === 'open' ? [
            'conflict_status' => 'resolved',
            'conflict_resolved_at' => now(),
            'conflict_resolution_reason' => $expired ? 'Donation expired.' : 'Reservation cancelled.',
        ] : []));
        $request->deliveries()->whereIn('status', Delivery::ACTIVE_STATUSES)->update(['status' => 'cancelled']);
        $request->handoverOtps()->whereNull('verified_at')->update(['expires_at' => now()]);
    }

    public function recordCollection(Food $food, FoodRequest $request): void
    {
        if ($food->original_quantity === null) {
            return;
        }
        $qty = $request->requested_quantity !== null ? (float) $request->requested_quantity : (float) $food->original_quantity;
        $nextCollected = round((float) $food->collected_quantity + $qty, 3);
        abort_if($nextCollected > round((float) $food->reserved_quantity + (float) $food->received_quantity, 3), 409, 'Pickup exceeds reserved stock.');
        $food->forceFill(['collected_quantity' => $nextCollected])->save();
    }

    public function adminCancel(Food $food, string $scope, string $reason, User $admin, bool $dispatchNotifications = true): array
    {
        abort_if(in_array($food->status, ['cancelled', 'completed'], true), 409, 'This donation is already finalized.');

        $recipients = collect();
        if ($food->restaurant) {
            $recipients->push(['user' => $food->restaurant, 'role' => 'restaurant']);
        }

        if ($scope === 'available_only') {
            $reserved = (float) ($food->reserved_quantity ?? 0);
            $received = (float) ($food->received_quantity ?? 0);
            $remaining = (float) ($food->remaining_quantity ?? 0);

            if ($reserved <= 0 && $received <= 0) {
                $scope = 'all';
            } else {
                abort_if($remaining <= 0, 409, 'There is no remaining unreserved quantity to cancel.');
                $pendingRequests = $food->requests()->where('status', 'pending')->with('beneficiary')->get();
                foreach ($pendingRequests as $pending) {
                    $pending->update(['status' => 'cancelled', 'rejection_reason' => $reason]);
                    if ($pending->beneficiary) {
                        $recipients->push(['user' => $pending->beneficiary, 'role' => 'beneficiary']);
                    }
                }
                $food->forceFill([
                    'cancelled_quantity' => round((float) $food->cancelled_quantity + $remaining, 3),
                    'remaining_quantity' => 0,
                    'status' => $reserved <= 0 ? 'completed' : ($received > 0 ? 'partially_received' : 'reserved'),
                    'cancellation_reason' => $reason,
                    'cancelled_by' => $admin->id,
                    'cancelled_at' => now(),
                ])->save();
            }
        }

        if ($scope === 'all') {
            abort_unless($food->isCancellable(), 409, 'Cannot cancel a donation that already has active picked-up deliveries.');

            $activeRequests = $food->requests()
                ->whereIn('status', ['pending', ...FoodRequest::RESERVED])
                ->with(['beneficiary', 'deliveries.volunteer'])
                ->get();

            foreach ($activeRequests as $req) {
                if ($req->beneficiary) {
                    $recipients->push(['user' => $req->beneficiary, 'role' => 'beneficiary']);
                }
                foreach ($req->deliveries as $del) {
                    if ($del->volunteer && in_array($del->status, Delivery::ACTIVE_STATUSES, true)) {
                        $recipients->push(['user' => $del->volunteer, 'role' => 'volunteer']);
                    }
                }
                $req->handoverOtps()->whereNull('verified_at')->update(['expires_at' => now()]);
                $req->update(['status' => 'cancelled', 'rejection_reason' => $reason]);
                $req->deliveries()->whereIn('status', Delivery::ACTIVE_STATUSES)->update(['status' => 'cancelled']);
            }

            $food->forceFill([
                'status' => 'cancelled',
                'cancelled_quantity' => round((float) $food->original_quantity - (float) $food->received_quantity, 3),
                'remaining_quantity' => $food->original_quantity === null ? null : 0,
                'reserved_quantity' => $food->original_quantity === null ? null : 0,
                'cancellation_reason' => $reason,
                'cancelled_by' => $admin->id,
                'cancelled_at' => now(),
            ])->save();
        }

        $uniqueRecipients = $recipients->unique(fn ($entry) => $entry['user']->id)->values();
        $freshFood = $food->fresh();

        if ($dispatchNotifications) {
            $this->dispatchAdminCancelNotifications($freshFood, $scope, $reason, $uniqueRecipients);
        }

        return [
            'food' => $freshFood,
            'scope' => $scope,
            'notified_count' => $uniqueRecipients->count(),
            'recipients' => $uniqueRecipients,
            'reason' => $reason,
        ];
    }

    public function dispatchAdminCancelNotifications(Food $food, string $scope, string $reason, $recipients): void
    {
        $dispatcher = app(NotificationDispatcher::class);
        foreach ($recipients as $entry) {
            $dispatcher->send(
                $entry['user'],
                new DonationCancelledNotification($food, $scope, $reason, $entry['role'], 'admin'),
            );
        }
    }

    public function receive(Food $food, FoodRequest $request, ?float $received, bool $finish): void
    {
        abort_unless(in_array($request->status, FoodRequest::RESERVED, true)
            && $food->expirationCondition(now()) !== 'expired', 409, 'Only an active, unexpired reservation can be received.');

        if ($request->requested_quantity === null) {
            if ($received !== null) {
                throw ValidationException::withMessages(['received_quantity' => 'This listing only supports confirming the whole donation.']);
            }
            $food->update(['status' => 'completed']);
            $request->update(['status' => 'completed']);

            return;
        }

        $previous = (float) $request->received_quantity;
        $requested = (float) $request->requested_quantity;
        $received ??= $requested;
        if ($received < $previous || $received > $requested || $received <= 0
            || ($request->unit === 'meal' && floor($received) !== $received)) {
            throw ValidationException::withMessages(['received_quantity' => 'Enter the total received, up to the reserved quantity, without decreasing earlier receipts. Meals must be whole numbers.']);
        }
        $delta = round($received - $previous, 3);
        $done = $finish || $received === $requested;
        abort_if($request->type === 'delivery' && $finish && $received < $requested, 409, 'Food still in transit cannot be released to stock.');
        abort_if($delta <= 0 && !$done, 409, 'This quantity has already been received.');
        $this->adjust($food, $done ? -$request->unreceived() : -$delta, $delta);
        if ($request->type === 'pickup' || !$request->volunteer_confirmed_pickup_at) {
            $food->forceFill(['collected_quantity' => round((float) $food->collected_quantity + $delta, 3)])->save();
        }
        $updates = [
            'received_quantity' => $received,
            'status' => $done ? 'completed' : $request->status,
            'beneficiary_confirmed_at' => $done ? now() : null,
        ];
        if ($done && $request->conflict_status === 'open' && $request->volunteer_confirmed_delivery_at !== null) {
            $updates['conflict_status'] = 'resolved';
            $updates['conflict_resolved_at'] = now();
            $updates['conflict_resolution_reason'] = 'Beneficiary confirmed receipt.';
        }
        $request->update($updates);
    }

    private function adjust(Food $food, ?float $reservationChange, float $receivedChange): void
    {
        if ($reservationChange === null) {
            $food->update(['status' => $food->status === 'reserved' ? 'available' : 'reserved']);

            return;
        }

        $reserved = round((float) $food->reserved_quantity + $reservationChange, 3);
        $received = round((float) $food->received_quantity + $receivedChange, 3);
        $original = round((float) $food->original_quantity - (float) $food->cancelled_quantity, 3);
        $remaining = round($original - $reserved - $received, 3);
        abort_if(min($reserved, $received, $remaining) < 0, 409, 'The quantities have changed. Refresh and try again.');
        abort_if(abs(round($remaining + $reserved + $received, 3) - round($original, 3)) > 0.002, 409, 'Donation quantity ledger balance check failed.');
        $food->forceFill([
            'reserved_quantity' => $reserved,
            'received_quantity' => $received,
            'remaining_quantity' => $remaining,
            'status' => match (true) {
                $original === 0.0 => 'cancelled',
                $received === $original => 'completed',
                $received > 0 => 'partially_received',
                $reserved === $original => 'reserved',
                $reserved > 0 => 'partially_reserved',
                default => 'available',
            },
        ])->save();
    }
}
