<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class RequestCancelledNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private string $cancelledByRole,
        private string $recipientRole,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->benefitRequest->food?->title ?? ('#' . $this->benefitRequest->food_id);
        $actionUrl = match ($this->recipientRole) {
            'restaurant' => '/restaurant/requests',
            'volunteer' => '/volunteer/mine',
            default => '/my-requests',
        };

        return [
            'type' => 'request_cancelled',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'cancelled_by_role' => $this->cancelledByRole,
            'action_url' => $actionUrl,
            'message_ar' => "تم إلغاء طلب الاستفادة رقم #{$this->benefitRequest->id} للتبرع \"{$title}\" وتمت إعادة الكمية المتاحة تلقائياً.",
            'message_en' => "Benefit request #{$this->benefitRequest->id} for \"{$title}\" was cancelled and the reserved quantity has been released.",
        ];
    }
}
