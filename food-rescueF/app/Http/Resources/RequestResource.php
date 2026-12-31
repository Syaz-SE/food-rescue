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

        $viewer = $request->user();
        $private = $viewer?->role === 'admin' || $viewer?->id === $this->beneficiary_id
            || ($viewer?->role === 'volunteer' && $viewer->id === $delivery?->volunteer_id
                && in_array($delivery->status, ['on_the_way', 'picked_up', 'in_delivery'], true));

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
            'beneficiary_id' => $private ? ($this->beneficiary_id) : null,
            'beneficiary_name' => $private ? (optional($beneficiary)->full_name) : null,
            'beneficiary_phone' => $private ? ($beneficiaryProfile?->phone_number ?? optional($beneficiary)->phone) : null,
            'beneficiary_type' => $this->beneficiary_type,
            'beneficiary_need_level' => $private ? ($beneficiaryProfile?->priority_level ?? 'normal') : null,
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
            'delivery_address' => $private ? ($this->delivery_address) : null,
            'delivery_latitude' => $private ? ($this->delivery_latitude !== null ? (float) $this->delivery_latitude : null) : null,
            'delivery_longitude' => $private ? ($this->delivery_longitude !== null ? (float) $this->delivery_longitude : null) : null,
            'food_meal_equivalent' => $food?->equivalentMeals($food->original_quantity),
            'notes' => $private ? ($this->notes) : null,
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
