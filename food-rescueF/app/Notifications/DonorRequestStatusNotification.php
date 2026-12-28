<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class DonorRequestStatusNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private string $event,
        private ?string $volunteerName = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->benefitRequest->food?->title ?? ('#' . $this->benefitRequest->food_id);

        return [
            'type' => 'donor_request_' . $this->event,
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'event' => $this->event,
            'action_url' => '/restaurant/requests',
            'message_ar' => match ($this->event) {
                'volunteer_assigned' => "تم تعيين المتطوع" . ($this->volunteerName ? " ({$this->volunteerName})" : '') . " لاستلام الطلب #{$this->benefitRequest->id} على تبرعك \"{$title}\".",
                'auto_approved' => "تم اعتماد الطلب العاجل #{$this->benefitRequest->id} تلقائيًا على تبرعك \"{$title}\".",
                default => "تم اعتماد طلب الاستفادة #{$this->benefitRequest->id} على تبرعك \"{$title}\".",
            },
            'message_en' => match ($this->event) {
                'volunteer_assigned' => "Volunteer" . ($this->volunteerName ? " ({$this->volunteerName})" : '') . " has been assigned to collect request #{$this->benefitRequest->id} for your donation \"{$title}\".",
                'auto_approved' => "Urgent request #{$this->benefitRequest->id} for your donation \"{$title}\" was automatically approved.",
                default => "Benefit request #{$this->benefitRequest->id} for your donation \"{$title}\" has been approved.",
            },
        ];
    }
}
