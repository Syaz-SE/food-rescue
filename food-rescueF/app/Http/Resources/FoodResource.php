<?php

namespace App\Http\Resources;

use App\Support\DonationQuantity;
use Illuminate\Http\Resources\Json\JsonResource;

class FoodResource extends JsonResource
{
    public function toArray($request): array
    {
        $at = $request->attributes->get('monitoring_time') ?? now();
        $mealEquivalent = $this->meal_equivalent !== null
            ? (float) $this->meal_equivalent
            : DonationQuantity::mealEquivalent($this->original_quantity !== null ? (float) $this->original_quantity : null, $this->unit);

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'quantity' => $this->quantity,
            'original_quantity' => $this->original_quantity,
            'remaining_quantity' => $this->remaining_quantity,
            'reserved_quantity' => $this->reserved_quantity,
            'collected_quantity' => $this->collected_quantity,
            'received_quantity' => $this->received_quantity,
            'delivered_quantity' => $this->received_quantity,
            'meal_equivalent' => $mealEquivalent,
            'quantity_ledger' => $this->resource->quantityLedger(),
            'unit' => $this->unit,
            'category_id' => $this->category_id,
            'category' => $this->whenLoaded('category', fn () => $this->category?->only(['category_id', 'category_name', 'category_name_ar'])),
            'prep_datetime' => $this->prep_datetime?->toIso8601String(),
            'expiry_datetime' => $this->expiry_datetime?->toIso8601String(),
            'storage_temp' => $this->storage_temp,
            'price' => (float) $this->price,
            'location' => $this->location,
            'pickup_latitude' => $this->pickup_latitude !== null
                ? (float) $this->pickup_latitude
                : ($this->relationLoaded('donorOrganization') && $this->donorOrganization?->latitude !== null ? (float) $this->donorOrganization->latitude : null),
            'pickup_longitude' => $this->pickup_longitude !== null
                ? (float) $this->pickup_longitude
                : ($this->relationLoaded('donorOrganization') && $this->donorOrganization?->longitude !== null ? (float) $this->donorOrganization->longitude : null),
            'distance_km' => $this->when(array_key_exists('distance_km', $this->resource->getAttributes()) && $this->distance_km !== null, fn () => round((float) $this->distance_km, 2)),
            'image_url' => $this->image_url,
            'status' => $this->resource->currentStatus($at),
            'unified_status' => $this->resource->unifiedStatus($at),
            'expiration_condition' => $this->resource->expirationCondition($at),
            'seconds_until_expiry' => $this->expiry_datetime === null ? null : $this->expiry_datetime->getTimestamp() - $at->getTimestamp(),
            'cancellation_reason' => $this->cancellation_reason,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'can_edit' => $this->when(isset($this->reserved_requests_count) || isset($this->completed_requests_count), fn () => $this->resource->isEditable()),
            'can_cancel' => $this->when(isset($this->active_picked_up_count), fn () => $this->resource->isCancellable()),
            'can_direct_cancel' => $this->when(isset($this->reserved_requests_count) || isset($this->active_picked_up_count), fn () => $this->resource->canDirectCancel()),
            'pending_cancellation_request' => $this->whenLoaded('cancellationRequests', function () {
                $pending = $this->cancellationRequests->firstWhere('status', 'pending');

                return $pending ? [
                    'id' => $pending->id,
                    'reason' => $pending->reason,
                    'status' => $pending->status,
                    'created_at' => $pending->created_at?->toIso8601String(),
                ] : null;
            }),
            'requests_count' => $this->when(isset($this->requests_count), fn () => (int) $this->requests_count),
            'pending_requests_count' => $this->when(isset($this->pending_requests_count), fn () => (int) $this->pending_requests_count),
            'restaurant_id' => $this->user_id,
            'restaurant_name' => optional($this->restaurant)->full_name,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
