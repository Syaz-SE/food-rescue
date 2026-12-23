<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class ConflictResolvedNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private string $resolvedStatus,
        private string $reason,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'dual_confirmation_conflict_resolved',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'resolved_status' => $this->resolvedStatus,
            'reason' => $this->reason,
            'message_ar' => "قامت الإدارة بمعالجة تعارض التأكيد المزدوج للطلب #{$this->benefitRequest->id} وتحديث حالته إلى ({$this->resolvedStatus}). السبب: {$this->reason}",
            'message_en' => "Administration resolved the dual-confirmation conflict for request #{$this->benefitRequest->id} (status: {$this->resolvedStatus}). Reason: {$this->reason}",
        ];
    }
}
