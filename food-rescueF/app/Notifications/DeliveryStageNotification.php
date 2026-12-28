<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class DeliveryStageNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private string $stage,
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
            'admin' => '/admin/requests?request=' . $this->benefitRequest->id,
            default => '/my-requests',
        };

        $messagesAr = [
            'picked_up' => "تم توثيق استلام الطعام من الجهة المانحة للطلب #{$this->benefitRequest->id} (\"{$title}\").",
            'in_delivery' => "الطعام الخاص بالطلب #{$this->benefitRequest->id} (\"{$title}\") قيد التوصيل حاليًا.",
            'delivered' => "تم توثيق تسليم الطعام بنجاح للطلب #{$this->benefitRequest->id} (\"{$title}\").",
        ];

        $messagesEn = [
            'picked_up' => "Food pickup from donor has been confirmed for request #{$this->benefitRequest->id} (\"{$title}\").",
            'in_delivery' => "Food for request #{$this->benefitRequest->id} (\"{$title}\") is now in delivery.",
            'delivered' => "Food delivery has been confirmed and completed for request #{$this->benefitRequest->id} (\"{$title}\").",
        ];

        return [
            'type' => 'delivery_stage_' . $this->stage,
            'stage' => $this->stage,
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'action_url' => $actionUrl,
            'message_ar' => $messagesAr[$this->stage] ?? "تم تحديث مرحلة الطلب #{$this->benefitRequest->id}.",
            'message_en' => $messagesEn[$this->stage] ?? "Request #{$this->benefitRequest->id} delivery stage updated.",
        ];
    }
}
