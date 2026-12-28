<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class DualConfirmationConflictNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private string $conflictType,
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
            'type' => 'dual_confirmation_conflict',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'conflict_type' => $this->conflictType,
            'reason' => $this->reason,
            'action_url' => '/admin/matching',
            'message_ar' => "تنبيه تعارض تأكيد ثنائي للطلب #{$this->benefitRequest->id} (\"{$title}\") — النوع: {$this->conflictType}."
                . ($this->reason ? " التفاصيل: {$this->reason}" : ''),
            'message_en' => "Dual-confirmation conflict alert for request #{$this->benefitRequest->id} (\"{$title}\") — Type: {$this->conflictType}."
                . ($this->reason ? " Details: {$this->reason}" : ''),
        ];
    }
}
