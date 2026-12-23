<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class AccountStatusNotification extends Notification
{
    public function __construct(public readonly bool $active, public readonly ?string $reason = null)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->active ? 'account_reactivated' : 'account_suspended',
            'reason' => $this->reason,
            'message_en' => $this->active
                ? 'Your account has been reactivated.'
                : 'Your account has been suspended by an administrator.',
            'message_ar' => $this->active
                ? 'تمت إعادة تفعيل حسابك.'
                : 'تم إيقاف حسابك من قبل الإدارة.',
            'action_url' => '/account',
        ];
    }
}
