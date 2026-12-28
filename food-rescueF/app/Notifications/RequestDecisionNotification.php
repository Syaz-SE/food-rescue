<?php

namespace App\Notifications;

use App\Models\FoodRequest;

class RequestDecisionNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly FoodRequest $benefitRequest,
        private readonly string $decision,
        private readonly ?string $reason = null,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $this->benefitRequest->loadMissing('food');
        $title = $this->benefitRequest->food?->title ?? ('#'.$this->benefitRequest->food_id);

        [$titleAr, $titleEn] = match ($this->decision) {
            'auto_approved' => ['موافقة تلقائية على طلبك العاجل', 'Urgent Request Auto-Approved'],
            'accepted' => ['تم قبول طلب الاستفادة وحجز الكمية', 'Benefit Request Approved & Reserved'],
            default => ['تم رفض طلب الاستفادة', 'Benefit Request Rejected'],
        };

        return [
            'type' => 'request_'.$this->decision,
            'category' => 'request',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'decision' => $this->decision,
            'reason' => $this->reason,
            'title_ar' => $titleAr,
            'title_en' => $titleEn,
            'action_url' => '/my-requests',
            'message_ar' => match ($this->decision) {
                'auto_approved' => "تمت الموافقة التلقائية العاجلة على طلب الاستفادة رقم #{$this->benefitRequest->id} للتبرع \"{$title}\".",
                'accepted' => "تم قبول طلب الاستفادة رقم #{$this->benefitRequest->id} للتبرع \"{$title}\".",
                default => "تم رفض طلب الاستفادة رقم #{$this->benefitRequest->id} للتبرع \"{$title}\".".($this->reason ? " السبب: {$this->reason}" : ''),
            },
            'message_en' => match ($this->decision) {
                'auto_approved' => "Your urgent benefit request #{$this->benefitRequest->id} for \"{$title}\" was automatically approved.",
                'accepted' => "Your benefit request #{$this->benefitRequest->id} for \"{$title}\" was accepted.",
                default => "Your benefit request #{$this->benefitRequest->id} for \"{$title}\" was rejected.".($this->reason ? " Reason: {$this->reason}" : ''),
            },
        ];
    }
}
