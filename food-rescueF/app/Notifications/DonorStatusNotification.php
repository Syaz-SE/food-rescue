<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class DonorStatusNotification extends Notification
{
    public function __construct(public readonly string $event)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        [$english, $arabic] = match ($this->event) {
            'approved' => ['Your donor registration has been approved and your account is active.', 'تم اعتماد تسجيلك وتفعيل حساب المتبرع.'],
            'rejected' => ['Your donor registration needs corrections. View the reason in your dashboard.', 'أُعيد طلب تسجيلك للتصحيح. يمكنك عرض السبب في لوحة المتبرع.'],
            'deactivated' => ['Your donor account has been deactivated. View the details in your dashboard.', 'تم إيقاف حساب المتبرع. يمكنك عرض التفاصيل في لوحة المتبرع.'],
            'reactivated' => ['Your donor account is active again.', 'أُعيد تفعيل حساب المتبرع.'],
        };

        return [
            'type' => 'donor_'.$this->event,
            'message_en' => $english,
            'message_ar' => $arabic,
            'action_url' => '/restaurant',
        ];
    }
}
