<?php

namespace App\Notifications;

use App\Models\Food;
use Illuminate\Notifications\Notification;

class DonationExpirationNotification extends Notification
{
    public function __construct(
        private readonly Food $food,
        private readonly string $condition,
        private readonly string $recipientRole = 'admin',
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $food = $this->food;
        $donor = $food->donorOrganization?->org_name ?? $food->restaurant?->full_name;
        $expiry = $food->expiry_datetime->toIso8601String();
        $status = $food->currentStatus(now());
        $remaining = $food->remaining_quantity;
        $en = $this->condition === 'expired' ? 'Expired donation' : 'Donation near expiration';
        $ar = $this->condition === 'expired' ? 'تبرع منتهي الصلاحية' : 'تبرع قريب الانتهاء';

        return [
            'type' => 'donation_'.$this->condition,
            'food_id' => $food->id,
            'food_title' => $food->title,
            'donor_name' => $donor,
            'expiry_datetime' => $expiry,
            'status' => $status,
            'remaining_quantity' => $remaining,
            'unit' => $food->unit,
            'message_en' => "{$en} #{$food->id} · {$food->title} · {$donor} · {$expiry}",
            'message_ar' => "{$ar} #{$food->id} · {$food->title} · {$donor} · {$expiry}",
            'action_url' => $this->recipientRole === 'restaurant' ? '/restaurant/listings' : '/admin/foods?food='.$food->id,
        ];
    }
}
