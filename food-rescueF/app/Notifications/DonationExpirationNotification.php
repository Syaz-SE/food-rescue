<?php

namespace App\Notifications;

use App\Models\Food;

class DonationExpirationNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly Food $food,
        private readonly string $condition,
        private readonly string $recipientRole = 'admin',
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $food = $this->food;
        $donor = $food->donorOrganization?->org_name ?? $food->restaurant?->full_name;
        $expiry = $food->expiry_datetime->toIso8601String();
        $status = $food->currentStatus(now());
        $remaining = $food->remaining_quantity;
        $isExpired = $this->condition === 'expired';

        $en = $isExpired ? 'Expired donation' : 'Donation near expiration';
        $ar = $isExpired ? 'تبرع منتهي الصلاحية' : 'تبرع قريب الانتهاء';

        $actionUrl = match ($this->recipientRole) {
            'restaurant' => '/restaurant/listings',
            'beneficiary' => '/my-requests',
            'volunteer' => '/volunteer/mine',
            default => '/admin/foods?food='.$food->id,
        };

        $msgAr = match ($this->recipientRole) {
            'restaurant' => $isExpired
                ? "انتهت صلاحية التبرع \"{$food->title}\" (#{$food->id}) وأُغلقت الحجوزات غير المكتملة تلقائياً."
                : "اقترب انتهاء صلاحية التبرع \"{$food->title}\" (#{$food->id}) قبل {$expiry}.",
            'beneficiary' => "تم إلغاء طلبك تلقائياً لانتهاء صلاحية التبرع \"{$food->title}\" (#{$food->id}).",
            'volunteer' => "تم إلغاء مهمة التوصيل تلقائياً لانتهاء صلاحية التبرع \"{$food->title}\" (#{$food->id}).",
            default => "{$ar} #{$food->id} · {$food->title} · {$donor} · {$expiry}",
        };

        $msgEn = match ($this->recipientRole) {
            'restaurant' => $isExpired
                ? "Your donation \"{$food->title}\" (#{$food->id}) has expired and any unfulfilled reservations were closed automatically."
                : "Your donation \"{$food->title}\" (#{$food->id}) is approaching expiration ({$expiry}).",
            'beneficiary' => "Your request was automatically cancelled because donation \"{$food->title}\" (#{$food->id}) has expired.",
            'volunteer' => "Your assigned delivery was automatically cancelled because donation \"{$food->title}\" (#{$food->id}) has expired.",
            default => "{$en} #{$food->id} · {$food->title} · {$donor} · {$expiry}",
        };

        return [
            'type' => 'donation_'.$this->condition,
            'category' => $this->recipientRole === 'admin' ? 'admin' : 'donation',
            'food_id' => $food->id,
            'food_title' => $food->title,
            'donor_name' => $donor,
            'expiry_datetime' => $expiry,
            'status' => $status,
            'remaining_quantity' => $remaining,
            'remaining_meal_equivalent' => $food->equivalentMeals($remaining),
            'unit' => $food->unit,
            'title_ar' => $ar,
            'title_en' => $en,
            'message_en' => $msgEn,
            'message_ar' => $msgAr,
            'action_url' => $actionUrl,
        ];
    }
}
