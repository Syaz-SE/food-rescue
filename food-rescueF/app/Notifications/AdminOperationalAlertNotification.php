<?php

namespace App\Notifications;

class AdminOperationalAlertNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly string $alertType,
        private readonly array $details = [],
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $d = $this->details;
        $reqId = $d['request_id'] ?? null;
        $foodId = $d['food_id'] ?? null;
        $deliveryId = $d['delivery_id'] ?? null;
        $foodTitle = $d['food_title'] ?? ($foodId ? "#{$foodId}" : '');

        // Security invariant: never include raw OTP codes in administrator notifications.
        unset($d['otp'], $d['code'], $d['code_encrypted'], $d['code_hash']);

        return match ($this->alertType) {
            'urgent_request_overdue' => [
                'type' => 'urgent_request_overdue',
                'category' => 'admin',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'urgency_level' => $d['urgency_level'] ?? 'urgent',
                'elapsed_minutes' => $d['elapsed_minutes'] ?? null,
                'threshold_minutes' => $d['threshold_minutes'] ?? null,
                'hours_until_expiry' => $d['hours_until_expiry'] ?? null,
                'title_ar' => 'تنبيه: طلب عاجل تجاوز مهلة المراجعة',
                'title_en' => 'Alert: Overdue Urgent Request',
                'message_ar' => "تجاوز الطلب العاجل #{$reqId} للتبرع \"{$foodTitle}\" مهلة المعالجة ({$d['elapsed_minutes']} دقيقة تأخير؛ الصلاحية المتبقية {$d['hours_until_expiry']} ساعة).",
                'message_en' => "Urgent request #{$reqId} for \"{$foodTitle}\" exceeded the review deadline ({$d['elapsed_minutes']} min elapsed; {$d['hours_until_expiry']}h until expiry).",
                'action_url' => '/admin/matching',
            ],
            'urgent_request_auto_approved' => [
                'type' => 'urgent_request_auto_approved',
                'category' => 'admin',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'food_title' => $foodTitle,
                'beneficiary_id' => $d['beneficiary_id'] ?? null,
                'beneficiary_name' => $d['beneficiary_name'] ?? null,
                'trigger_rule' => $d['trigger_rule'] ?? null,
                'approved_at' => $d['approved_at'] ?? now()->toIso8601String(),
                'title_ar' => 'موافقة تلقائية على طلب عاجل',
                'title_en' => 'Urgent Request Auto-Approved',
                'message_ar' => "تمت الموافقة التلقائية على الطلب العاجل #{$reqId} للمستفيد \"{$d['beneficiary_name']}\" على التبرع \"{$foodTitle}\" وفق قاعدة الاستعجال التلقائي.",
                'message_en' => "Urgent request #{$reqId} for beneficiary \"{$d['beneficiary_name']}\" on donation \"{$foodTitle}\" was automatically approved by urgent matching rules.",
                'action_url' => '/admin/requests',
            ],
            'dual_confirmation_conflict' => [
                'type' => 'dual_confirmation_conflict',
                'category' => 'admin',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'conflict_type' => $d['conflict_type'] ?? 'manual_conflict',
                'reported_by_role' => $d['reported_by_role'] ?? null,
                'reason' => $d['reason'] ?? null,
                'title_ar' => 'تنبيه: تعارض في التأكيد المزدوج',
                'title_en' => 'Alert: Dual-Confirmation Conflict',
                'message_ar' => "تم رصد تعارض في التأكيد المزدوج للطلب #{$reqId} للتبرع \"{$foodTitle}\"".(!empty($d['reason']) ? " — السبب: {$d['reason']}" : '.'),
                'message_en' => "A dual-confirmation conflict was detected for request #{$reqId} (\"{$foodTitle}\")".(!empty($d['reason']) ? " — Reason: {$d['reason']}" : '.'),
                'action_url' => '/admin/matching',
            ],
            'dual_confirmation_delayed' => [
                'type' => 'dual_confirmation_delayed',
                'category' => 'admin',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'conflict_type' => $d['conflict_type'] ?? 'confirmation_delay',
                'elapsed_minutes' => $d['elapsed_minutes'] ?? null,
                'title_ar' => 'تنبيه: تأخر استكمال التأكيد المزدوج',
                'title_en' => 'Alert: Dual-Confirmation Overdue',
                'message_ar' => "أكّد أحد الطرفين التسليم للطلب #{$reqId} (\"{$foodTitle}\") ولم يؤكّد الطرف الآخر منذ {$d['elapsed_minutes']} دقيقة.",
                'message_en' => "One party confirmed handover for request #{$reqId} (\"{$foodTitle}\"), while the counterparty has not confirmed for {$d['elapsed_minutes']} minutes.",
                'action_url' => '/admin/matching',
            ],
            'otp_verification_failures' => [
                'type' => 'otp_verification_failures',
                'category' => 'admin',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'stage' => $d['stage'] ?? 'donor_handover',
                'attempts' => $d['attempts'] ?? null,
                'actor_role' => $d['actor_role'] ?? null,
                'title_ar' => 'تنبيه أمني: فشل متكرر في التحقق من رمز التسليم',
                'title_en' => 'Security Alert: Repeated OTP Verification Failures',
                'message_ar' => "تم تسجيل {$d['attempts']} محاولات فاشلة متتالية للتحقق من رمز التسليم للطلب #{$reqId} (\"{$foodTitle}\"). يرجى مراجعة الحالة.",
                'message_en' => "{$d['attempts']} consecutive failed handover OTP verification attempts were recorded for request #{$reqId} (\"{$foodTitle}\"). Please review.",
                'action_url' => '/admin/matching',
            ],
            'delivery_stuck' => [
                'type' => 'delivery_stuck',
                'category' => 'admin',
                'delivery_id' => $deliveryId,
                'request_id' => $reqId,
                'food_id' => $foodId,
                'delivery_status' => $d['delivery_status'] ?? null,
                'elapsed_minutes' => $d['elapsed_minutes'] ?? null,
                'title_ar' => 'تنبيه: مهمة توصيل متوقفة أو متأخرة',
                'title_en' => 'Alert: Stuck or Delayed Delivery',
                'message_ar' => "مهمة التوصيل #{$deliveryId} للطلب #{$reqId} (\"{$foodTitle}\") عالقة في حالة ({$d['delivery_status']}) منذ {$d['elapsed_minutes']} دقيقة.",
                'message_en' => "Delivery #{$deliveryId} for request #{$reqId} (\"{$foodTitle}\") has remained in status ({$d['delivery_status']}) for {$d['elapsed_minutes']} minutes.",
                'action_url' => '/admin/deliveries',
            ],
            'volunteer_acceptance_expired' => [
                'type' => 'volunteer_acceptance_expired',
                'category' => 'admin',
                'delivery_id' => $deliveryId,
                'request_id' => $reqId,
                'food_id' => $foodId,
                'volunteer_id' => $d['volunteer_id'] ?? null,
                'title_ar' => 'انتهاء مهلة قبول المتطوع للمهمة',
                'title_en' => 'Volunteer Task Acceptance Deadline Expired',
                'message_ar' => "انتهت مهلة قبول المتطوع لمهمة التوصيل #{$deliveryId} للطلب #{$reqId} (\"{$foodTitle}\"). أُعيد الطلب لقائمة بانتظار تعيين متطوع.",
                'message_en' => "The volunteer acceptance deadline expired for delivery #{$deliveryId} (request #{$reqId}, \"{$foodTitle}\"). The request is ready for reassignment.",
                'action_url' => '/admin/deliveries',
            ],
            default => [
                'type' => $this->alertType,
                'category' => 'admin',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'delivery_id' => $deliveryId,
                'title_ar' => 'تنبيه تشغيلي للإدارة',
                'title_en' => 'Operational Alert',
                'message_ar' => $d['message_ar'] ?? 'يرجى مراجعة التنبيه التشغيلي في لوحة الإدارة.',
                'message_en' => $d['message_en'] ?? 'Please review this operational alert in the administration dashboard.',
                'action_url' => $d['action_url'] ?? '/admin',
            ],
        };
    }
}
