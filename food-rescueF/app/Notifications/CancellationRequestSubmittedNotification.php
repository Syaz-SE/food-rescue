<?php

namespace App\Notifications;

use App\Models\DonationCancellationRequest;
use Illuminate\Notifications\Notification;

class CancellationRequestSubmittedNotification extends Notification
{
    public function __construct(private DonationCancellationRequest $cancellationRequest)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $food = $this->cancellationRequest->food;
        $title = $food?->title ?? ('#' . $this->cancellationRequest->food_id);

        return [
            'type' => 'donation_cancellation_requested',
            'cancellation_request_id' => $this->cancellationRequest->id,
            'food_id' => $this->cancellationRequest->food_id,
            'reason' => $this->cancellationRequest->reason,
            'action_url' => '/admin/foods?food=' . $this->cancellationRequest->food_id,
            'message_ar' => "قدّم المتبرع طلب إلغاء للتبرع المحجوز \"{$title}\" (#{$this->cancellationRequest->food_id}). السبب: {$this->cancellationRequest->reason}",
            'message_en' => "A donor submitted a cancellation request for reserved donation \"{$title}\" (#{$this->cancellationRequest->food_id}). Reason: {$this->cancellationRequest->reason}",
        ];
    }
}
