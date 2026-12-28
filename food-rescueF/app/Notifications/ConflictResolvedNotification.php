<?php

namespace App\Notifications;

use App\Models\FoodRequest;

class ConflictResolvedNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly FoodRequest $benefitRequest,
        private readonly string $resolvedStatus,
        private readonly string $reason,
        private readonly string $recipientRole = 'beneficiary',
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $actionUrl = match ($this->recipientRole) {
            'restaurant' => '/restaurant/requests',
            'volunteer' => '/volunteer/mine',
            'admin' => '/admin/matching',
            default => '/my-requests',
        };

        return [
            'type' => 'dual_confirmation_conflict_resolved',
            'category' => 'delivery',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'resolved_status' => $this->resolvedStatus,
            'reason' => $this->reason,
            'title_ar' => 'تمت معالجة تعارض التأكيد المزدوج',
            'title_en' => 'Dual-Confirmation Conflict Resolved',
            'action_url' => $actionUrl,
            'message_ar' => "قامت الإدارة بمعالجة تعارض التأكيد المزدوج للطلب #{$this->benefitRequest->id} وتحديث حالته إلى ({$this->resolvedStatus}). السبب: {$this->reason}",
            'message_en' => "Administration resolved the dual-confirmation conflict for request #{$this->benefitRequest->id} (status: {$this->resolvedStatus}). Reason: {$this->reason}",
        ];
    }
}
