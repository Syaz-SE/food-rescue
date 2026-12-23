<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class RequestDecisionNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private string $decision,
        private ?string $reason = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->benefitRequest->food?->title ?? ('#' . $this->benefitRequest->food_id);

        return [
            'type' => 'request_' . $this->decision,
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'decision' => $this->decision,
            'reason' => $this->reason,
            'action_url' => '/my-requests',
            'message_ar' => match ($this->decision) {
                'auto_approved' => "تمت الموافقة التلقائية العاجلة على طلب الاستفادة رقم #{$this->benefitRequest->id} للتبرع \"{$title}\".",
                'accepted' => "تم قبول طلب الاستفادة رقم #{$this->benefitRequest->id} للتبرع \"{$title}\".",
                default => "تم رفض طلب الاستفادة رقم #{$this->benefitRequest->id} للتبرع \"{$title}\"." . ($this->reason ? " السبب: {$this->reason}" : ''),
            },
            'message_en' => match ($this->decision) {
                'auto_approved' => "Your urgent benefit request #{$this->benefitRequest->id} for \"{$title}\" was automatically approved.",
                'accepted' => "Your benefit request #{$this->benefitRequest->id} for \"{$title}\" was accepted.",
                default => "Your benefit request #{$this->benefitRequest->id} for \"{$title}\" was rejected." . ($this->reason ? " Reason: {$this->reason}" : ''),
            },
        ];
    }
}
