<?php

namespace App\Notifications;

use App\Models\TermsVersion;

class TermsUpdatedNotification extends BasePlatformNotification
{
    public function __construct(public readonly TermsVersion $termsVersion)
    {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $requires = (bool) $this->termsVersion->requires_acceptance;
        $version = $this->termsVersion->version;

        return [
            'type' => 'terms_updated',
            'category' => 'policy',
            'version' => $version,
            'title' => $this->termsVersion->title,
            'title_ar' => 'تحديث سياسات وشروط المنصة',
            'title_en' => 'Platform Terms & Conditions Updated',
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
