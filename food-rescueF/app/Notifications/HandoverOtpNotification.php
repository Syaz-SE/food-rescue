<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class HandoverOtpNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private string $recipientRole,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->benefitRequest->food?->title ?? ('#' . $this->benefitRequest->food_id);
        $actionUrl = $this->recipientRole === 'volunteer' ? '/volunteer/mine' : '/my-requests';

        // Never leak the raw OTP inside notification tables or logs; the authorized recipient fetches it securely via API.
        return [
            'type' => 'handover_otp_ready',
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'recipient_role' => $this->recipientRole,
            'action_url' => $actionUrl,
            'message_ar' => "رمز تأكيد استلام الطعام للطلب #{$this->benefitRequest->id} (\"{$title}\") جاهز. اعرضه للمتبرع عند الاستلام.",
            'message_en' => "Your food handover OTP for request #{$this->benefitRequest->id} (\"{$title}\") is ready. Show it to the donor during collection.",
        ];
    }
}
