<?php

namespace App\Services;

use App\Models\Food;
use App\Models\FoodRequest;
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
        $quantity = $request->unreceived();
        $this->ensureAvailable($food, $quantity);
        $this->adjust($food, $quantity, 0);
        $request->update(['status' => 'accepted']);
    }

    public function cancel(Food $food, FoodRequest $request): void
    {
        if (in_array($request->status, FoodRequest::RESERVED, true)) {
            $this->adjust($food, $request->unreceived() === null ? null : -$request->unreceived(), 0);
        }
        $request->update(['status' => 'cancelled']);
        $request->delivery()->update(['status' => 'cancelled']);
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
        $this->adjust($food, $done ? -$request->unreceived() : -$delta, $delta);
        $request->update(['received_quantity' => $received, 'status' => $done ? 'completed' : $request->status]);
    }

    private function adjust(Food $food, ?float $reservationChange, float $receivedChange): void
    {
        if ($reservationChange === null) {
            $food->update(['status' => $food->status === 'reserved' ? 'available' : 'reserved']);

            return;
        }

        $reserved = round((float) $food->reserved_quantity + $reservationChange, 3);
        $received = round((float) $food->received_quantity + $receivedChange, 3);
        $original = (float) $food->original_quantity;
        $remaining = round($original - $reserved - $received, 3);
        abort_if(min($reserved, $received, $remaining) < 0, 409, 'The quantities have changed. Refresh and try again.');
        abort_if(abs(round($remaining + $reserved + $received, 3) - round($original, 3)) > 0.002, 409, 'Donation quantity ledger balance check failed.');
        $food->forceFill([
            'reserved_quantity' => $reserved,
            'received_quantity' => $received,
            'remaining_quantity' => $remaining,
            'status' => match (true) {
                $received === $original => 'completed',
                $received > 0 => 'partially_received',
                $reserved === $original => 'reserved',
                $reserved > 0 => 'partially_reserved',
                default => 'available',
            },
        ])->save();
    }
}
