<?php

namespace App\Notifications;

use App\Models\FoodRequest;

class DelayedRequestReminderNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly FoodRequest $benefitRequest,
        private readonly int $escalationLevel,
        private readonly int $waitingMinutes,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $title = $this->benefitRequest->food?->title ?? ('#' . $this->benefitRequest->food_id);

        return [
            'type' => 'delayed_request_reminder',
            'category' => 'admin',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'escalation_level' => $this->escalationLevel,
            'waiting_minutes' => $this->waitingMinutes,
            'title_ar' => "تذكير متصاعد (مستوى {$this->escalationLevel})",
            'title_en' => "Escalated Reminder (Level {$this->escalationLevel})",
            'message_ar' => "تذكير متصاعد (مستوى {$this->escalationLevel}): طلب الاستفادة #{$this->benefitRequest->id} للتبرع \"{$title}\" بانتظار المراجعة منذ {$this->waitingMinutes} دقيقة.",
            'message_en' => "Escalated reminder (Level {$this->escalationLevel}): Benefit request #{$this->benefitRequest->id} for \"{$title}\" has been awaiting review for {$this->waitingMinutes} minutes.",
            'action_url' => '/admin/matching',
        ];
    }
}
