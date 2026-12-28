<?php

namespace App\Http\Resources;

use App\Support\GeoDistance;
use Illuminate\Http\Resources\Json\JsonResource;

class DeliveryResource extends JsonResource
{
    public function toArray($request): array
    {
<<<<<<< Updated upstream
=======
        $req = $this->relationLoaded('request') ? $this->request : null;
        $food = $req && $req->relationLoaded('food') ? $req->food : null;
        $donorOrg = $food && $food->relationLoaded('donorOrganization') ? $food->donorOrganization : null;
        $donorUser = $food && $food->relationLoaded('restaurant') ? $food->restaurant : null;
        $benUser = $req && $req->relationLoaded('beneficiary') ? $req->beneficiary : null;
        $benProfile = $benUser && $benUser->relationLoaded('beneficiary') ? $benUser->beneficiary : null;

        $pickupAddress = $this->pickup_address ?? $food?->location ?? $donorOrg?->address;
        $pickupLat = $this->pickup_latitude !== null
            ? (float) $this->pickup_latitude
            : ($food?->pickup_latitude !== null ? (float) $food->pickup_latitude : ($donorOrg?->latitude !== null ? (float) $donorOrg->latitude : null));
        $pickupLng = $this->pickup_longitude !== null
            ? (float) $this->pickup_longitude
            : ($food?->pickup_longitude !== null ? (float) $food->pickup_longitude : ($donorOrg?->longitude !== null ? (float) $donorOrg->longitude : null));

        $deliveryAddress = $this->delivery_address ?? $req?->delivery_address;
        $deliveryLat = $this->delivery_latitude !== null
            ? (float) $this->delivery_latitude
            : ($req?->delivery_latitude !== null ? (float) $req->delivery_latitude : ($benProfile?->latitude !== null ? (float) $benProfile->latitude : null));
        $deliveryLng = $this->delivery_longitude !== null
            ? (float) $this->delivery_longitude
            : ($req?->delivery_longitude !== null ? (float) $req->delivery_longitude : ($benProfile?->longitude !== null ? (float) $benProfile->longitude : null));

        $routeDistanceKm = GeoDistance::validCoordinates($pickupLat, $pickupLng) && GeoDistance::validCoordinates($deliveryLat, $deliveryLng)
            ? round(GeoDistance::km($pickupLat, $pickupLng, $deliveryLat, $deliveryLng), 2)
            : null;

        // Requirement 5.3.3: Full donor & beneficiary contact details are shown once the volunteer accepts the task (or to admin).
        $showFullContacts = $request?->user()?->role === 'admin'
            || in_array($this->status, ['on_the_way', 'picked_up', 'in_delivery', 'delivered'], true);

        $deadlineSeconds = $this->status === 'awaiting_acceptance' && $this->acceptance_deadline_at
            ? $this->acceptance_deadline_at->getTimestamp() - now()->getTimestamp()
            : null;

>>>>>>> Stashed changes
        return [
            'id' => $this->id,
            'request_id' => $this->request_id,
            'volunteer_id' => $this->volunteer_id,
            'volunteer_name' => optional($this->volunteer)->full_name,
            'status' => $this->status,
<<<<<<< Updated upstream
=======
            'assigned_by' => $this->assigned_by,
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'acceptance_deadline_at' => $this->acceptance_deadline_at?->toIso8601String(),
            'acceptance_seconds_remaining' => $deadlineSeconds,
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'picked_up_at' => $this->picked_up_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'declined_at' => $this->declined_at?->toIso8601String(),
            'decline_reason' => $this->decline_reason,
            'food_title' => $food?->title,
            'food_location' => $pickupAddress,
            'pickup_address' => $pickupAddress,
            'pickup_latitude' => $pickupLat,
            'pickup_longitude' => $pickupLng,
            'restaurant_name' => $donorOrg?->org_name ?? $donorUser?->full_name,
            'donor_contact_person' => $showFullContacts ? ($donorOrg?->contact_person ?? $donorUser?->full_name) : null,
            'donor_phone' => $showFullContacts ? ($donorOrg?->phone_number ?? $donorUser?->phone) : null,
            'beneficiary_name' => $benUser?->full_name,
            'beneficiary_phone' => $showFullContacts ? ($benProfile?->phone_number ?? $benUser?->phone) : null,
            'delivery_address' => $deliveryAddress,
            'delivery_latitude' => $deliveryLat,
            'delivery_longitude' => $deliveryLng,
            'route_distance_km' => $routeDistanceKm,
            'requested_quantity' => $req?->requested_quantity,
            'unit' => $req?->unit,
            'can_verify_pickup_otp' => $this->status === 'on_the_way' && $req?->handover_verified_at === null,
            'can_verify_delivery_otp' => in_array($this->status, ['picked_up', 'in_delivery'], true) && $req?->status === 'in_progress',
>>>>>>> Stashed changes
            'request' => new RequestResource($this->whenLoaded('request')),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
