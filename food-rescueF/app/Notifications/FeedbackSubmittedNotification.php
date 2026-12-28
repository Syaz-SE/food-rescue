<?php

namespace App\Notifications;

use App\Models\BeneficiaryFeedback;

class FeedbackSubmittedNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly BeneficiaryFeedback $feedback,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        return [
            'type' => 'beneficiary_feedback_submitted',
            'category' => 'admin',
            'feedback_id' => $this->feedback->id,
            'request_id' => $this->feedback->request_id,
            'subject' => $this->feedback->subject,
            'title_ar' => 'ملاحظة جديدة من مستفيد',
            'title_en' => 'New Beneficiary Feedback',
            'action_url' => '/admin/feedback',
            'message_ar' => "وردت ملاحظة جديدة من مستفيد بعنوان: \"{$this->feedback->subject}\".",
            'message_en' => "New beneficiary feedback submitted: \"{$this->feedback->subject}\".",
        ];
    }
}
