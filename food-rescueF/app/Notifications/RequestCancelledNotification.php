<?php

namespace App\Notifications;

use App\Models\FoodRequest;

class RequestCancelledNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly FoodRequest $benefitRequest,
        private readonly string $cancelledByRole,
        private readonly string $recipientRole,
        private readonly ?string $reason = null,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $this->benefitRequest->loadMissing('food');
        $title = $this->benefitRequest->food?->title ?? ('#'.$this->benefitRequest->food_id);
        $actionUrl = match ($this->recipientRole) {
            'restaurant' => '/restaurant/requests',
            'volunteer' => '/volunteer/mine',
            default => '/my-requests',
        };
        $reasonSuffixAr = $this->reason ? " السبب: {$this->reason}" : '';
        $reasonSuffixEn = $this->reason ? " Reason: {$this->reason}" : '';

        return [
            'type' => 'request_cancelled',
            'category' => 'request',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'cancelled_by_role' => $this->cancelledByRole,
            'reason' => $this->reason,
            'title_ar' => 'إلغاء طلب الاستفادة',
            'title_en' => 'Benefit Request Cancelled',
            'action_url' => $actionUrl,
            'message_ar' => "تم إلغاء طلب الاستفادة رقم #{$this->benefitRequest->id} للتبرع \"{$title}\" وتمت إعادة الكمية المتاحة تلقائياً.{$reasonSuffixAr}",
            'message_en' => "Benefit request #{$this->benefitRequest->id} for \"{$title}\" was cancelled and the reserved quantity has been released.{$reasonSuffixEn}",
        ];
    }
}
