<?php

namespace App\Notifications;

use App\Models\FoodRequest;
use Illuminate\Support\Carbon;

class HandoverOtpNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly FoodRequest $benefitRequest,
        private readonly string $recipientRole,
        private readonly string $stage = 'donor_handover',
        private readonly ?Carbon $expiresAt = null,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $this->benefitRequest->loadMissing('food');
        $title = $this->benefitRequest->food?->title ?? ('#'.$this->benefitRequest->food_id);
        $isDeliveryReceipt = $this->stage === 'beneficiary_delivery';
        $isDonorPickup = $this->stage === 'donor_pickup';
        $isDonorNotification = $this->recipientRole === 'restaurant' && !$isDonorPickup;

        $actionUrl = match ($this->recipientRole) {
            'restaurant' => '/restaurant/requests',
            'volunteer' => '/volunteer/mine',
            default => '/my-requests',
        };

        $type = match (true) {
            $isDonorPickup => 'donor_pickup_otp_ready',
            $isDonorNotification => 'donor_handover_otp_ready',
            $isDeliveryReceipt => 'delivery_receipt_otp_ready',
            default => 'handover_otp_ready',
        };

        [$titleAr, $titleEn, $msgAr, $msgEn] = match (true) {
            $isDonorPickup => [
                'رمز تسليم الطعام للمتطوع جاهز',
                'Donor Pickup OTP Ready',
                "رمز التحقق (OTP) لتسليم الطعام من جهتكم للمتطوع في الطلب #{$this->benefitRequest->id} (\"{$title}\") جاهز في لوحة الطلبات.",
                "Your pickup handover OTP for request #{$this->benefitRequest->id} (\"{$title}\") is ready. Show it to the volunteer to confirm food pickup.",
            ],
            $isDonorNotification => [
                'رمز تسليم التبرع جاهز للتحقق',
                'Food Handover OTP Ready for Verification',
                "التبرع \"{$title}\" (الطلب #{$this->benefitRequest->id}) جاهز للتسليم. اطلب رمز التحقق (OTP) من المستلم وأدخله لتأكيد التسليم.",
                "Donation \"{$title}\" (request #{$this->benefitRequest->id}) is ready for handover. Request the 6-digit OTP from the recipient and verify it to record handover.",
            ],
            $isDeliveryReceipt => [
                'رمز تأكيد الاستلام النهائي جاهز',
                'Final Delivery Receipt OTP Ready',
                "رمز تأكيد استلام التوصيل للطلب #{$this->benefitRequest->id} (\"{$title}\") جاهز. اعرضه للمتطوع عند وصول الطعام.",
                "Your delivery receipt OTP for request #{$this->benefitRequest->id} (\"{$title}\") is ready. Show it to the volunteer when receiving the food.",
            ],
            default => [
                'رمز تأكيد استلام الطعام جاهز',
                'Food Handover OTP Ready',
                "رمز تأكيد استلام الطعام للطلب #{$this->benefitRequest->id} (\"{$title}\") جاهز. اعرضه للمتبرع عند الاستلام.",
                "Your food handover OTP for request #{$this->benefitRequest->id} (\"{$title}\") is ready. Show it to the donor during collection.",
            ],
        };

        // Never leak the raw OTP inside notification tables, logs, or WebSocket frames;
        // authorized recipients fetch the 6-digit code strictly via GET /api/requests/{id}/handover-otp.
        return [
            'type' => $type,
            'category' => 'otp',
            'stage' => $this->stage,
            'request_id' => $this->benefitRequest->id,
            'food_id' => $this->benefitRequest->food_id,
            'recipient_role' => $this->recipientRole,
            'expires_at' => $this->expiresAt?->toIso8601String(),
            'title_ar' => $titleAr,
            'title_en' => $titleEn,
            'action_url' => $actionUrl,
            'message_ar' => $msgAr,
            'message_en' => $msgEn,
        ];
    }
}
