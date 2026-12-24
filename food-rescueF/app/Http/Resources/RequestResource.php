<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class RequestResource extends JsonResource
{
    public function toArray($request): array
    {
        $delivery = $this->delivery;
        $beneficiary = $this->beneficiary;
        $beneficiaryProfile = $beneficiary && $beneficiary->relationLoaded('beneficiary') ? $beneficiary->beneficiary : null;
        $food = $this->food;
        $rating = $this->relationLoaded('rating') ? $this->rating : null;

        return [
            'id' => $this->id,
            'food_id' => $this->food_id,
            'food_title' => optional($food)->title,
            'food_image' => optional($food)->image_url,
            'food_location' => optional($food)->location,
            'food_original_quantity' => optional($food)->original_quantity,
            'food_remaining_quantity' => optional($food)->remaining_quantity,
            'food_received_quantity' => optional($food)->received_quantity,
            'food_status' => $food?->currentStatus(now()),
            'restaurant_id' => optional($food)->user_id,
            'restaurant_name' => optional(optional($food)->restaurant)->full_name,
            'beneficiary_id' => $this->beneficiary_id,
            'beneficiary_name' => optional($beneficiary)->full_name,
            'beneficiary_phone' => $beneficiaryProfile?->phone_number ?? optional($beneficiary)->phone,
            'beneficiary_type' => $this->beneficiary_type,
            'beneficiary_need_level' => $beneficiaryProfile?->priority_level ?? 'normal',
            'requested_quantity' => $this->requested_quantity,
            'requested_meals' => $this->unit === 'meal' ? $this->requested_quantity : null,
            'received_quantity' => $this->received_quantity,
            'unit' => $this->unit,
            'category' => $food?->relationLoaded('category') ? $food->category?->only(['category_id', 'category_name', 'category_name_ar']) : null,
            'rejection_reason' => $this->rejection_reason,
            'delivery_id' => $delivery?->id,
            'volunteer_id' => optional($delivery)->volunteer_id,
            'volunteer_name' => optional(optional($delivery)->volunteer)->full_name,
            'type' => $this->type,
            'collection_method' => $this->type,
            'expected_collection_time' => $this->expected_collection_time?->toIso8601String(),
            'delivery_address' => $this->delivery_address,
            'delivery_latitude' => $this->delivery_latitude !== null ? (float) $this->delivery_latitude : null,
            'delivery_longitude' => $this->delivery_longitude !== null ? (float) $this->delivery_longitude : null,
            'food_meal_equivalent' => $food?->meal_equivalent !== null ? (float) $food->meal_equivalent : null,
            'notes' => $this->notes,
            'status' => $this->status,
            'delivery_status' => optional($delivery)->status,
            'tracking_stage' => $this->resource->trackingStage(),
            'tracking_timeline' => $this->resource->trackingTimeline(),
            'can_cancel' => $this->resource->canBeCancelledByBeneficiary(),
            'can_view_delivery_otp' => $this->type === 'delivery'
                && $this->status === 'in_progress'
                && in_array($delivery?->status, ['picked_up', 'in_delivery'], true)
                && $this->beneficiary_confirmed_at === null,
            'can_rate' => $this->status === 'completed' && $rating === null,
            'rating' => $rating ? [
                'id' => $rating->id,
                'rating' => $rating->rating,
                'comment' => $rating->comment,
                'created_at' => $rating->created_at?->toIso8601String(),
            ] : null,
            'delivery_updated_at' => optional($delivery?->updated_at)->toIso8601String(),
            'donor_confirmed_at' => $this->donor_confirmed_at?->toIso8601String(),
            'handover_verified_at' => $this->handover_verified_at?->toIso8601String(),
            'volunteer_confirmed_pickup_at' => $this->volunteer_confirmed_pickup_at?->toIso8601String(),
            'volunteer_confirmed_delivery_at' => $this->volunteer_confirmed_delivery_at?->toIso8601String(),
            'beneficiary_confirmed_at' => $this->beneficiary_confirmed_at?->toIso8601String(),
            'dual_confirmation_status' => $this->resource->dualConfirmationStatus(),
            'conflict_status' => $this->conflict_status,
            'conflict_type' => $this->resource->detectConflictType(),
            'conflict_resolution_reason' => $this->conflict_resolution_reason,
            'auto_approved' => (bool) $this->auto_approved,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
