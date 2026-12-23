<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class PhoneChangeOtpNotification extends Notification
{
    public function __construct(public readonly string $newPhone, public readonly string $code)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'phone_change_otp',
            'new_phone' => $this->newPhone,
            'message_en' => "Verification code to confirm your new phone number ({$this->newPhone}): {$this->code}",
            'message_ar' => "رمز التحقق لتأكيد رقم هاتفك الجديد ({$this->newPhone}): {$this->code}",
            'action_url' => '/account',
        ];
    }
}
