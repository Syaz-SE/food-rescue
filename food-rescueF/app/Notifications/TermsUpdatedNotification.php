<?php

namespace App\Notifications;

use App\Models\TermsVersion;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TermsUpdatedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly TermsVersion $termsVersion)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $requires = (bool) $this->termsVersion->requires_acceptance;
        $version = $this->termsVersion->version;

        return [
            'type' => 'terms_updated',
            'version' => $version,
            'title' => $this->termsVersion->title,
            'summary' => $this->termsVersion->summary,
            'requires_acceptance' => $requires,
            'published_at' => optional($this->termsVersion->published_at)->toIso8601String(),
            'message_ar' => $requires
                ? "تم تحديث سياسات وشروط استخدام منصة إكرام (الإصدار {$version}). يرجى مراجعة السياسات والموافقة عليها للمتابعة."
                : "تم تحديث سياسات وشروط استخدام منصة إكرام (الإصدار {$version}). يمكنك الاطلاع على التحديثات من صفحة السياسات.",
            'message_en' => $requires
                ? "Platform Terms & Conditions have been updated (v{$version}). Please review and accept the updated policies to continue."
                : "Platform Terms & Conditions have been updated (v{$version}). You can review the changes on the Terms page.",
            'action_url' => '/terms',
        ];
    }
}
