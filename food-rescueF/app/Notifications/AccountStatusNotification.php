<?php

namespace App\Notifications;

class AccountStatusNotification extends BasePlatformNotification
{
    public readonly bool $active;

    public function __construct(bool|string $active, public readonly ?string $reason = null)
    {
        $this->active = is_bool($active)
            ? $active
            : in_array(strtolower($active), ['active', 'activated', 'reactivated', '1', 'true'], true);
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $reason = $this->reason ? trim($this->reason) : null;

        return [
            'type' => $this->active ? 'account_reactivated' : 'account_suspended',
            'category' => 'account',
            'reason' => $reason,
            'title_ar' => $this->active ? 'إعادة تفعيل الحساب' : 'إيقاف الحساب',
            'title_en' => $this->active ? 'Account Reactivated' : 'Account Suspended',
            'message_en' => $this->active
                ? 'Your account has been reactivated and you can now access the platform.'
                : 'Your account has been suspended by an administrator.'.($reason ? " Reason: {$reason}" : ''),
            'message_ar' => $this->active
                ? 'تمت إعادة تفعيل حسابك ويمكنك الآن استخدام المنصة.'
                : 'تم إيقاف حسابك من قبل الإدارة.'.($reason ? " السبب: {$reason}" : ''),
            'action_url' => '/account',
        ];
    }
}
