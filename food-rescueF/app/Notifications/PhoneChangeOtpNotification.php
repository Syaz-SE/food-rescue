<?php

namespace App\Notifications;

class PhoneChangeOtpNotification extends BasePlatformNotification
{
    public function __construct(
        public readonly string $newPhone,
        public readonly string $code,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        return [
            'type' => 'phone_change_otp',
            'category' => 'otp',
            'new_phone' => $this->newPhone,
            'title_ar' => 'رمز التحقق لتغيير رقم الهاتف',
            'title_en' => 'Phone Change Verification Code',
            'message_en' => "Verification code to confirm your new phone number ({$this->newPhone}): {$this->code}",
            'message_ar' => "رمز التحقق لتأكيد رقم هاتفك الجديد ({$this->newPhone}): {$this->code}",
            'action_url' => '/account',
        ];
    }

    /**
     * Never transmit raw OTP codes inside WebSocket broadcast payloads.
     */
    protected function broadcastPayload(object $notifiable): array
    {
        return [
            'type' => 'phone_change_otp',
            'category' => 'otp',
            'new_phone' => $this->newPhone,
            'title_ar' => 'رمز التحقق لتغيير رقم الهاتف',
            'title_en' => 'Phone Change Verification Code',
            'message_en' => "A verification code for your new phone number ({$this->newPhone}) has been issued. Open your account notifications to view it.",
            'message_ar' => "تم إصدار رمز التحقق لتأكيد رقم هاتفك الجديد ({$this->newPhone}). افتح صفحة الحساب أو الإشعارات لعرضه.",
            'action_url' => '/account',
        ];
    }
}
