<?php

namespace App\Notifications;

class VolunteerReviewNotification extends BasePlatformNotification
{
    public function __construct(
        public readonly bool $approved,
        public readonly ?string $reason = null,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $reason = $this->reason ? trim($this->reason) : null;

        return [
            'type' => $this->approved ? 'volunteer_approved' : 'volunteer_rejected',
            'category' => 'account',
            'reason' => $reason,
            'title_ar' => $this->approved ? 'تم اعتماد حساب المتطوع' : 'تم رفض طلب تسجيل المتطوع',
            'title_en' => $this->approved ? 'Volunteer Account Approved' : 'Volunteer Verification Rejected',
            'message_en' => $this->approved
                ? 'Your volunteer registration has been approved and your account is active.'
                : 'Your volunteer application was rejected and requires corrections or updated documents.'.($reason ? " Reason: {$reason}" : ''),
            'message_ar' => $this->approved
                ? 'تم اعتماد طلب تسجيل المتطوع وتفعيل حسابك بنجاح.'
                : 'تم رفض طلب تسجيل المتطوع ويحتاج إلى تصحيح أو مستندات إضافية.'.($reason ? " السبب: {$reason}" : ''),
            'action_url' => $this->approved ? '/volunteer' : '/volunteer/registration',
        ];
    }
}
