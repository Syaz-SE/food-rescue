<?php

namespace App\Notifications;

use App\Models\Food;
use Illuminate\Notifications\Notification;

class DonationCancelledNotification extends Notification
{
    public function __construct(
        private Food $food,
        private string $scope,
        private string $reason,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $partial = $this->scope === 'available_only';

        return [
            'type' => 'donation_cancelled',
            'food_id' => $this->food->id,
            'scope' => $this->scope,
            'reason' => $this->reason,
            'status' => $this->food->status,
            'remaining_quantity' => $this->food->remaining_quantity,
            'unit' => $this->food->unit,
            'message_ar' => $partial
                ? "تم إلغاء الجزء المتاح غير المحجوز من التبرع \"{$this->food->title}\" من قبل الإدارة. السبب: {$this->reason}"
                : "تم إلغاء التبرع \"{$this->food->title}\" من قبل الإدارة. السبب: {$this->reason}",
            'message_en' => $partial
                ? "The remaining unreserved portion of donation \"{$this->food->title}\" was cancelled by administration. Reason: {$this->reason}"
                : "Donation \"{$this->food->title}\" was cancelled by administration. Reason: {$this->reason}",
        ];
    }
}
