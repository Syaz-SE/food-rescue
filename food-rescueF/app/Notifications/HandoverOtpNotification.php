<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Notifications\Notification;

class HandoverOtpNotification extends Notification
{
    public function __construct(
        private FoodRequest $benefitRequest,
        private string $recipientRole,
        private string $stage = 'donor_handover',
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->benefitRequest->food?->title ?? ('#' . $this->benefitRequest->food_id);
        $actionUrl = match ($this->recipientRole) {
            'volunteer' => '/volunteer/mine',
            'restaurant' => '/restaurant/requests',
            default => '/my-requests',
        };
        $isDeliveryReceipt = $this->stage === 'beneficiary_delivery';
        $isDonorPickup = $this->stage === 'donor_pickup';

        // Never leak the raw OTP inside notification tables or logs; the authorized recipient fetches it securely via API.
        return [
            'type' => $isDeliveryReceipt
                ? 'delivery_receipt_otp_ready'
                : ($isDonorPickup ? 'donor_pickup_otp_ready' : 'handover_otp_ready'),
            'stage' => $this->stage,
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'recipient_role' => $this->recipientRole,
            'action_url' => $actionUrl,
            'message_ar' => $isDeliveryReceipt
                ? "رمز تأكيد استلام التوصيل للطلب #{$this->benefitRequest->id} (\"{$title}\") جاهز. اعرضه للمتطوع عند وصول الطعام."
                : ($isDonorPickup
                    ? "رمز التحقق (OTP) لتسليم الطعام من جهتكم للمتطوع في الطلب #{$this->benefitRequest->id} (\"{$title}\") جاهز في لوحة الطلبات."
                    : "رمز تأكيد استلام الطعام للطلب #{$this->benefitRequest->id} (\"{$title}\") جاهز. اعرضه للمتبرع عند الاستلام."),
            'message_en' => $isDeliveryReceipt
                ? "Your delivery receipt OTP for request #{$this->benefitRequest->id} (\"{$title}\") is ready. Show it to the volunteer when receiving the food."
                : ($isDonorPickup
                    ? "Your pickup handover OTP for request #{$this->benefitRequest->id} (\"{$title}\") is ready. Show it to the volunteer to confirm food pickup."
                    : "Your food handover OTP for request #{$this->benefitRequest->id} (\"{$title}\") is ready. Show it to the donor during collection."),
        ];
    }
}
