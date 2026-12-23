<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class VolunteerReviewNotification extends Notification
{
    public function __construct(public readonly bool $approved, public readonly ?string $reason = null)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->approved ? 'volunteer_approved' : 'volunteer_rejected',
            'reason' => $this->reason,
            'message_en' => $this->approved
                ? 'Your volunteer registration has been approved and your account is active.'
                : 'Your volunteer application was rejected and requires corrections.',
            'message_ar' => $this->approved
                ? 'تم اعتماد طلب تسجيل المتطوع وتفعيل حسابك.'
                : 'تم رفض طلب تسجيل المتطوع ويحتاج إلى تصحيح.',
            'action_url' => $this->approved ? '/volunteer' : '/volunteer/registration',
        ];
    }
}
