<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class FoodResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'quantity' => $this->quantity,
            'original_quantity' => $this->original_quantity,
            'remaining_quantity' => $this->remaining_quantity,
            'unit' => $this->unit,
            'category_id' => $this->category_id,
            'category' => $this->whenLoaded('category', fn () => $this->category?->only(['category_id', 'category_name', 'category_name_ar'])),
            'prep_datetime' => $this->prep_datetime?->toIso8601String(),
            'expiry_datetime' => $this->expiry_datetime?->toIso8601String(),
            'storage_temp' => $this->storage_temp,
            'price' => (float) $this->price,
            'location' => $this->location,
            'image_url' => $this->image_url,
            'status' => $this->status,
            'restaurant_id' => $this->user_id,
            'restaurant_name' => optional($this->restaurant)->full_name,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
