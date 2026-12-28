<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Privacy-safe request summary for Donors (Requirement 3.1 & 3.3).
 * Explicitly omits beneficiary phone, email, national ID, address, need level,
 * and all personal/sensitive beneficiary attributes.
 */
class DonorRequestResource extends JsonResource
{
    public function toArray($request): array
    {
        $delivery = $this->delivery;
        $food = $this->food;

        return [
            'id' => $this->id,
            'food_id' => $this->food_id,
            'food_title' => optional($food)->title,
            'food_status' => $food?->currentStatus(now()),
            'reserved_quantity' => $this->requested_quantity,
            'requested_quantity' => $this->requested_quantity,
            'received_quantity' => $this->received_quantity,
            'unit' => $this->unit,
            'type' => $this->type,
            'collection_method' => $this->type,
            'expected_collection_time' => $this->expected_collection_time?->toIso8601String(),
            'status' => $this->status,
            'delivery_status' => optional($delivery)->status,
            'tracking_stage' => $this->resource->trackingStage(),
            'tracking_timeline' => $this->resource->trackingTimeline(),
            'volunteer_name' => $this->type === 'delivery' ? optional(optional($delivery)->volunteer)->full_name : null,
            'donor_confirmed_at' => $this->donor_confirmed_at?->toIso8601String(),
            'handover_verified_at' => $this->handover_verified_at?->toIso8601String(),
            'conflict_status' => $this->conflict_status,
            'conflict_type' => $this->resource->detectConflictType(),
            'can_verify_handover_otp' => $this->handover_verified_at === null
                && $food?->expirationCondition(now()) !== 'expired'
                && (
                    ($this->type === 'pickup' && $this->status === 'accepted')
                    || ($this->type === 'delivery' && $delivery?->status === 'on_the_way')
                ),
            'can_view_pickup_otp' => $this->handover_verified_at === null
                && $food?->expirationCondition(now()) !== 'expired'
                && $this->type === 'delivery'
                && $delivery?->status === 'on_the_way',
            'rejection_reason' => $this->rejection_reason,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
