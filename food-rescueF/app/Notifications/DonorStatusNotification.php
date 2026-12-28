<?php

namespace App\Notifications;

class DonorStatusNotification extends BasePlatformNotification
{
    public function __construct(
        public readonly string $event,
        public readonly ?string $reason = null,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $reason = $this->reason ? trim($this->reason) : null;

        [$titleEn, $titleAr, $english, $arabic, $actionUrl] = match ($this->event) {
            'approved' => [
                'Donor Account Approved',
                'تم اعتماد حساب الجهة المانحة',
                'Your donor registration has been approved and your account is active.',
                'تم اعتماد تسجيلك وتفعيل حساب الجهة المانحة بنجاح.',
                '/restaurant',
            ],
            'rejected' => [
                'Donor Registration Rejected',
                'تم رفض طلب تسجيل الجهة المانحة',
                'Your donor registration needs corrections or additional documents.'.($reason ? " Reason: {$reason}" : ' View the reason in your dashboard.'),
                'أُعيد طلب تسجيلك للتصحيح أو استكمال المستندات.'.($reason ? " السبب: {$reason}" : ' يمكنك عرض السبب في لوحة المتبرع.'),
                '/restaurant/registration',
            ],
            'deactivated' => [
                'Donor Account Deactivated',
                'تم إيقاف حساب الجهة المانحة',
                'Your donor account has been deactivated.'.($reason ? " Reason: {$reason}" : ' View the details in your dashboard.'),
                'تم إيقاف حساب الجهة المانحة.'.($reason ? " السبب: {$reason}" : ' يمكنك عرض التفاصيل في لوحة المتبرع.'),
                '/restaurant',
            ],
            default => [
                'Donor Account Reactivated',
                'إعادة تفعيل حساب الجهة المانحة',
                'Your donor account is active again.',
                'أُعيد تفعيل حساب الجهة المانحة بنجاح.',
                '/restaurant',
            ],
        };

        return [
            'type' => 'donor_'.$this->event,
            'category' => 'account',
            'reason' => $reason,
            'title_en' => $titleEn,
            'title_ar' => $titleAr,
            'message_en' => $english,
            'message_ar' => $arabic,
            'action_url' => $actionUrl,
        ];
    }
}
