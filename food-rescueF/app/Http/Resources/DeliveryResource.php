<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class DeliveryResource extends JsonResource
{
    public function toArray($request): array
    {
        $req = $this->relationLoaded('request') ? $this->request : null;

        return [
            'id' => $this->id,
            'request_id' => $this->request_id,
            'volunteer_id' => $this->volunteer_id,
            'volunteer_name' => optional($this->volunteer)->full_name,
            'status' => $this->status,
            'assigned_by' => $this->assigned_by,
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'acceptance_deadline_at' => $this->acceptance_deadline_at?->toIso8601String(),
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'picked_up_at' => $this->picked_up_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'declined_at' => $this->declined_at?->toIso8601String(),
            'decline_reason' => $this->decline_reason,
            'food_title' => $req?->food?->title,
            'food_location' => $req?->food?->location,
            'restaurant_name' => $req?->food?->restaurant?->full_name,
            'beneficiary_name' => $req?->beneficiary?->full_name,
            'delivery_address' => $req?->delivery_address,
            'delivery_latitude' => $req?->delivery_latitude !== null ? (float) $req->delivery_latitude : null,
            'delivery_longitude' => $req?->delivery_longitude !== null ? (float) $req->delivery_longitude : null,
            'requested_quantity' => $req?->requested_quantity,
            'unit' => $req?->unit,
            'can_verify_delivery_otp' => in_array($this->status, ['picked_up', 'in_delivery'], true) && $req?->status === 'in_progress',
            'request' => new RequestResource($this->whenLoaded('request')),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
