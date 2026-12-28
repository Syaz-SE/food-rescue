<?php

namespace App\Notifications;

use App\Models\DonationCancellationRequest;

class CancellationRequestDecisionNotification extends BasePlatformNotification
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
        $status = $this->cancellationRequest->status;
        $note = $this->cancellationRequest->admin_decision_reason;

        return [
            'type' => 'donation_cancellation_'.$status,
            'category' => 'donation',
            'cancellation_request_id' => $this->cancellationRequest->id,
            'food_id' => $this->cancellationRequest->food_id,
            'status' => $status,
            'reason' => $note,
            'title_ar' => $status === 'rejected' ? 'رفض طلب إلغاء التبرع' : 'قرار الإدارة حول إلغاء التبرع',
            'title_en' => $status === 'rejected' ? 'Cancellation Request Rejected' : 'Cancellation Request Approved',
            'action_url' => '/restaurant/listings',
            'message_ar' => match ($status) {
                'approved_all' => "وافقت الإدارة على إلغاء التبرع \"{$title}\" بالكامل.".($note ? " ملاحظة: {$note}" : ''),
                'approved_available_only' => "وافقت الإدارة على إلغاء الجزء المتاح غير المحجوز فقط من التبرع \"{$title}\".".($note ? " ملاحظة: {$note}" : ''),
                default => "رفضت الإدارة طلب إلغاء التبرع \"{$title}\".".($note ? " السبب: {$note}" : ''),
            },
            'message_en' => match ($status) {
                'approved_all' => "Administration approved cancelling donation \"{$title}\" completely.".($note ? " Note: {$note}" : ''),
                'approved_available_only' => "Administration approved cancelling only the unreserved portion of donation \"{$title}\".".($note ? " Note: {$note}" : ''),
                default => "Administration rejected your cancellation request for donation \"{$title}\".".($note ? " Reason: {$note}" : ''),
            },
        ];
    }
}
