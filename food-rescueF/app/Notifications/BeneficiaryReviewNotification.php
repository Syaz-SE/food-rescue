<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class BeneficiaryReviewNotification extends Notification
{
    public function __construct(public readonly bool $approved)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->approved ? 'beneficiary_approved' : 'beneficiary_rejected',
            'message_en' => $this->approved ? 'Your beneficiary application has been verified.' : 'Your beneficiary application needs corrections.',
            'message_ar' => $this->approved ? 'تم التحقق من طلب تسجيل المستفيد.' : 'طلب تسجيل المستفيد بحاجة إلى تصحيح.',
            'action_url' => $this->approved ? '/browse' : '/beneficiary/registration',
        ];
    }
}
