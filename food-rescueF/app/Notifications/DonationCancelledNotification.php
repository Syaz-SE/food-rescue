<?php

namespace App\Notifications;

use App\Models\Food;

class DonationCancelledNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly Food $food,
        private readonly string $scope,
        private readonly string $reason,
        private readonly string $recipientRole = 'restaurant',
        private readonly string $cancelledBy = 'admin',
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $partial = $this->scope === 'available_only';
        $actorAr = $this->cancelledBy === 'restaurant' ? 'المتبرع' : 'الإدارة';
        $actorEn = $this->cancelledBy === 'restaurant' ? 'the donor' : 'administration';

        $actionUrl = match ($this->recipientRole) {
            'beneficiary' => '/my-requests',
            'volunteer' => '/volunteer/mine',
            'admin' => '/admin/foods?food='.$this->food->id,
            default => '/restaurant/listings',
        };

        return [
            'type' => 'donation_cancelled',
            'category' => 'donation',
            'food_id' => $this->food->id,
            'scope' => $this->scope,
            'cancelled_by' => $this->cancelledBy,
            'reason' => $this->reason,
            'status' => $this->food->status,
            'remaining_quantity' => $this->food->remaining_quantity,
            'unit' => $this->food->unit,
            'title_ar' => $partial ? 'إلغاء جزئي للتبرع' : 'إلغاء التبرع الغذائي',
            'title_en' => $partial ? 'Donation Partially Cancelled' : 'Donation Cancelled',
            'action_url' => $actionUrl,
            'message_ar' => $partial
                ? "تم إلغاء الجزء المتاح غير المحجوز من التبرع \"{$this->food->title}\" من قبل {$actorAr}. السبب: {$this->reason}"
                : "تم إلغاء التبرع \"{$this->food->title}\" من قبل {$actorAr}. السبب: {$this->reason}",
            'message_en' => $partial
                ? "The remaining unreserved portion of donation \"{$this->food->title}\" was cancelled by {$actorEn}. Reason: {$this->reason}"
                : "Donation \"{$this->food->title}\" was cancelled by {$actorEn}. Reason: {$this->reason}",
        ];
    }
}
