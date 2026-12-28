<?php

namespace App\Notifications;

use App\Models\DonationCancellationRequest;

class CancellationRequestSubmittedNotification extends BasePlatformNotification
{
    public function __construct(private readonly DonationCancellationRequest $cancellationRequest)
    {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $this->cancellationRequest->loadMissing('food');
        $food = $this->cancellationRequest->food;
        $title = $food?->title ?? ('#'.$this->cancellationRequest->food_id);

        return [
            'type' => 'donation_cancellation_requested',
            'category' => 'admin',
            'cancellation_request_id' => $this->cancellationRequest->id,
            'food_id' => $this->cancellationRequest->food_id,
            'reason' => $this->cancellationRequest->reason,
            'title_ar' => 'طلب إلغاء تبرع محجوز',
            'title_en' => 'Donation Cancellation Requested',
            'action_url' => '/admin/foods?food='.$this->cancellationRequest->food_id,
            'message_ar' => "قدّم المتبرع طلب إلغاء للتبرع المحجوز \"{$title}\" (#{$this->cancellationRequest->food_id}). السبب: {$this->cancellationRequest->reason}",
            'message_en' => "A donor submitted a cancellation request for reserved donation \"{$title}\" (#{$this->cancellationRequest->food_id}). Reason: {$this->cancellationRequest->reason}",
        ];
    }
}
