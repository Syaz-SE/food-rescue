<?php

namespace App\Notifications;

class PasswordResetOtpNotification extends BasePlatformNotification
{
    public function __construct(
        public readonly string $channel,
        public readonly string $target,
        public readonly string $code,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $channelAr = $this->channel === 'email' ? 'البريد الإلكتروني' : 'رقم الهاتف';
        $channelEn = $this->channel === 'email' ? 'email' : 'phone number';

        return [
            'type' => 'password_reset_otp',
            'category' => 'account',
            'channel' => $this->channel,
            'target' => $this->target,
            'title_ar' => 'رمز استعادة كلمة المرور',
            'title_en' => 'Password Recovery Code',
            'message_en' => "Password reset verification code sent to your {$channelEn} ({$this->target}): {$this->code}",
            'message_ar' => "رمز التحقق لاستعادة كلمة المرور المرسل إلى {$channelAr} ({$this->target}): {$this->code}",
            'action_url' => '/forgot-password',
        ];
    }

    protected function broadcastPayload(object $notifiable): array
    {
        $payload = $this->payload($notifiable);
        $payload['message_en'] = 'A password recovery verification code has been issued.';
        $payload['message_ar'] = 'تم إصدار رمز تحقق لاستعادة كلمة المرور.';

        return $payload;
    }
}
