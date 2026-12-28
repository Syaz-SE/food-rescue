<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class DelayedRequestReminderNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private int $escalationLevel,
        private int $waitingMinutes,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->benefitRequest->food?->title ?? ('#' . $this->benefitRequest->food_id);

        return [
            'type' => 'delayed_request_reminder',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'escalation_level' => $this->escalationLevel,
            'waiting_minutes' => $this->waitingMinutes,
            'action_url' => '/admin/matching',
            'message_ar' => "تذكير متصاعد (مستوى {$this->escalationLevel}): طلب الاستفادة #{$this->benefitRequest->id} للتبرع \"{$title}\" بانتظار المراجعة منذ {$this->waitingMinutes} دقيقة.",
            'message_en' => "Escalated reminder (Level {$this->escalationLevel}): Benefit request #{$this->benefitRequest->id} for \"{$title}\" has been awaiting review for {$this->waitingMinutes} minutes.",
        ];
    }
}
