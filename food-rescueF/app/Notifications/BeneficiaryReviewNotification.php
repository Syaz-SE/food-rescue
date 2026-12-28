<?php

namespace App\Notifications;

class BeneficiaryReviewNotification extends BasePlatformNotification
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
            'type' => $this->approved ? 'beneficiary_approved' : 'beneficiary_rejected',
            'category' => 'account',
            'reason' => $reason,
            'title_ar' => $this->approved ? 'تم توثيق حساب المستفيد' : 'تم رفض طلب توثيق المستفيد',
            'title_en' => $this->approved ? 'Beneficiary Account Verified' : 'Beneficiary Verification Rejected',
            'message_en' => $this->approved
                ? 'Your beneficiary application has been verified and your account is now active.'
                : 'Your beneficiary application was rejected and needs updated details or documents.'.($reason ? " Reason: {$reason}" : ''),
            'message_ar' => $this->approved
                ? 'تم التحقق من طلب تسجيل المستفيد وتفعيل حسابك بنجاح.'
                : 'تم رفض طلب تسجيل المستفيد ويحتاج إلى تصحيح أو مستندات إضافية.'.($reason ? " السبب: {$reason}" : ''),
            'action_url' => $this->approved ? '/browse' : '/beneficiary/registration',
        ];
    }
}
