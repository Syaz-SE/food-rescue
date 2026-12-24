<?php

namespace App\Notifications;

use App\Models\BeneficiaryFeedback;
use Illuminate\Notifications\Notification;

class FeedbackSubmittedNotification extends Notification
{
    public function __construct(
        private BeneficiaryFeedback $feedback,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'beneficiary_feedback_submitted',
            'feedback_id' => $this->feedback->id,
            'request_id' => $this->feedback->request_id,
            'subject' => $this->feedback->subject,
            'action_url' => '/admin/feedback',
            'message_ar' => "وردت ملاحظة جديدة من مستفيد بعنوان: \"{$this->feedback->subject}\".",
            'message_en' => "New beneficiary feedback submitted: \"{$this->feedback->subject}\".",
        ];
    }
}
