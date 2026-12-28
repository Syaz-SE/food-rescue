<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class PasswordResetOtpNotification extends Notification
{
    public function __construct(
        public readonly string $channel,
        public readonly string $target,
        public readonly string $code,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $channelAr = $this->channel === 'email' ? 'البريد الإلكتروني' : 'رقم الهاتف';
        $channelEn = $this->channel === 'email' ? 'email' : 'phone number';

        return [
            'type' => 'password_reset_otp',
            'channel' => $this->channel,
            'target' => $this->target,
            'message_en' => "Password reset verification code sent to your {$channelEn} ({$this->target}): {$this->code}",
            'message_ar' => "رمز التحقق لاستعادة كلمة المرور المرسل إلى {$channelAr} ({$this->target}): {$this->code}",
            'action_url' => '/forgot-password',
        ];
    }
}
