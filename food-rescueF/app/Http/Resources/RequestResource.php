<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class RequestResource extends JsonResource
{
    public function toArray($request): array
    {
        $delivery = $this->delivery;
        return [
            'id' => $this->id,
            'food_id' => $this->food_id,
            'food_title' => optional($this->food)->title,
            'food_image' => optional($this->food)->image_url,
            'restaurant_id' => optional($this->food)->user_id,
            'restaurant_name' => optional(optional($this->food)->restaurant)->full_name,
            'beneficiary_id' => $this->beneficiary_id,
            'beneficiary_name' => optional($this->beneficiary)->full_name,
            'beneficiary_type' => $this->beneficiary_type,
            'requested_quantity' => $this->requested_quantity,
            'requested_meals' => $this->unit === 'meal' ? $this->requested_quantity : null,
            'received_quantity' => $this->received_quantity,
            'unit' => $this->unit,
            'category' => $this->food?->relationLoaded('category') ? $this->food->category?->only(['category_id', 'category_name', 'category_name_ar']) : null,
            'rejection_reason' => $this->rejection_reason,
            'delivery_id' => $delivery?->id,
            'volunteer_id' => optional($delivery)->volunteer_id,
            'volunteer_name' => optional(optional($delivery)->volunteer)->full_name,
            'type' => $this->type,
            'delivery_address' => $this->delivery_address,
            'notes' => $this->notes,
            'status' => $this->status,
            'delivery_status' => optional($delivery)->status,
<<<<<<< Updated upstream
=======
            'delivery_updated_at' => optional($delivery?->updated_at)->toIso8601String(),
            'rating' => $this->relationLoaded('rating') && $this->rating ? [
                'id' => $this->rating->id,
                'rating' => $this->rating->rating,
                'feedback' => $this->rating->feedback,
                'created_at' => optional($this->rating->created_at)->toIso8601String(),
            ] : null,
            'can_rate' => $this->status === 'completed' && !($this->relationLoaded('rating') && $this->rating),
>>>>>>> Stashed changes
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
