<?php

namespace App\Notifications;

use App\Models\Delivery;
use Illuminate\Notifications\Notification;

class DeliveryAssignedNotification extends Notification
{
    public function __construct(
        private Delivery $delivery,
        private string $event = 'assigned',
        private ?string $reason = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->delivery->request?->food?->title ?? ('#' . $this->delivery->request_id);

        return [
            'type' => 'delivery_' . $this->event,
            'delivery_id' => $this->delivery->id,
            'request_id' => $this->delivery->request_id,
            'reason' => $this->reason,
            'action_url' => $this->event === 'assigned' ? '/volunteer/mine' : '/admin/deliveries',
            'message_ar' => match ($this->event) {
                'declined' => "اعتذر المتطوع عن مهمة التوصيل #{$this->delivery->id} (الطلب #{$this->delivery->request_id})." . ($this->reason ? " السبب: {$this->reason}" : ''),
                'accepted' => "قبل المتطوع مهمة التوصيل #{$this->delivery->id} للطلب #{$this->delivery->request_id}.",
                default => "تم إسناد مهمة توصيل جديدة إليك (#{$this->delivery->id}) للتبرع \"{$title}\". يرجى القبول أو الاعتذار.",
            },
            'message_en' => match ($this->event) {
                'declined' => "Volunteer declined delivery #{$this->delivery->id} (request #{$this->delivery->request_id})." . ($this->reason ? " Reason: {$this->reason}" : ''),
                'accepted' => "Volunteer accepted delivery #{$this->delivery->id} for request #{$this->delivery->request_id}.",
                default => "A new delivery task (#{$this->delivery->id}) for \"{$title}\" has been assigned to you. Please accept or decline.",
            },
        ];
    }
}
