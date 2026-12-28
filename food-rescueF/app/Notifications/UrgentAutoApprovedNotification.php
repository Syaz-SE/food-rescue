<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class UrgentAutoApprovedNotification extends Notification
{
    public function __construct(private FoodRequest $benefitRequest) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->benefitRequest->food?->title ?? ('#' . $this->benefitRequest->food_id);

        return [
            'type' => 'urgent_request_auto_approved',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'action_url' => '/admin/requests?request=' . $this->benefitRequest->id,
            'message_ar' => "تم الاعتماد التلقائي العاجل للطلب #{$this->benefitRequest->id} على التبرع \"{$title}\" بسبب قرب انتهاء الصلاحية وتجاوز مهلة المراجعة.",
            'message_en' => "Urgent request #{$this->benefitRequest->id} for \"{$title}\" was automatically approved due to imminent expiration and admin wait threshold.",
        ];
    }
}
