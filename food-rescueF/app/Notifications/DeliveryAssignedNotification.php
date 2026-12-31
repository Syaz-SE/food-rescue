<?php

namespace App\Notifications;

use App\Models\Delivery;

class DeliveryAssignedNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly Delivery $delivery,
        private readonly string $event = 'assigned',
        private readonly ?string $reason = null,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $this->delivery->loadMissing(['request.food']);
        $req = $this->delivery->request;
        $food = $req?->food;
        $title = $food?->title ?? ('#'.$this->delivery->request_id);
        $pickupLocation = $food?->location;
        $deliveryLocation = $req?->delivery_address;
        $deadlineAt = $this->delivery->acceptance_deadline_at;
        $deadlineMinutes = $deadlineAt
            ? max(0, (int) now()->diffInMinutes($deadlineAt, false))
            : (int) config('notifications.volunteer_acceptance_deadline_minutes', 30);

        $qty = $req?->requested_quantity;
        $unit = $req?->unit;
        $qtySummary = $qty !== null
            ? rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.').($unit ? " {$unit}" : '')
            : null;

        $actionUrl = match ($this->event) {
            'assigned', 'reassigned', 'deadline_expired', 'cancelled' => '/volunteer/mine',
            default => '/admin/deliveries',
        };

        [$titleAr, $titleEn, $msgAr, $msgEn] = match ($this->event) {
            'declined' => [
                'اعتذار متطوع عن مهمة توصيل',
                'Volunteer Declined Delivery',
                "اعتذر المتطوع عن مهمة التوصيل #{$this->delivery->id} (الطلب #{$this->delivery->request_id}).".($this->reason ? " السبب: {$this->reason}" : ''),
                "Volunteer declined delivery #{$this->delivery->id} (request #{$this->delivery->request_id}).".($this->reason ? " Reason: {$this->reason}" : ''),
            ],
            'accepted' => [
                'قبول المتطوع لمهمة التوصيل',
                'Volunteer Accepted Delivery',
                "قبل المتطوع مهمة التوصيل #{$this->delivery->id} للطلب #{$this->delivery->request_id} (\"{$title}\").",
                "Volunteer accepted delivery #{$this->delivery->id} for request #{$this->delivery->request_id} (\"{$title}\").",
            ],
            'reassigned' => [
                'تغيير إسناد مهمة التوصيل',
                'Delivery Task Reassigned',
                "تمت إعادة إسناد مهمة التوصيل #{$this->delivery->id} للطلب #{$this->delivery->request_id} (\"{$title}\") إلى متطوع آخر.",
                "Delivery task #{$this->delivery->id} for request #{$this->delivery->request_id} (\"{$title}\") has been reassigned to another volunteer.",
            ],
            'deadline_expired' => [
                'انتهاء مهلة قبول مهمة التوصيل',
                'Delivery Acceptance Deadline Expired',
                "انتهت مهلة قبول مهمة التوصيل #{$this->delivery->id} للتبرع \"{$title}\" وتمت إعادة الطلب لقائمة التعيين.",
                "The acceptance deadline for delivery task #{$this->delivery->id} (\"{$title}\") expired and the task was returned for reassignment.",
            ],
            'cancelled' => [
                'إلغاء مهمة التوصيل',
                'Delivery Task Cancelled',
                "تم إلغاء مهمة التوصيل #{$this->delivery->id} للتبرع \"{$title}\".".($this->reason ? " السبب: {$this->reason}" : ''),
                "Delivery task #{$this->delivery->id} for \"{$title}\" has been cancelled.".($this->reason ? " Reason: {$this->reason}" : ''),
            ],
            default => [
                'مهمة توصيل جديدة مسندة إليك',
                'New Delivery Task Assigned',
                "تم إسناد مهمة توصيل جديدة إليك (#{$this->delivery->id}) للتبرع \"{$title}\""
                    .($qtySummary ? " ({$qtySummary})" : '')
                    .($pickupLocation ? " — الاستلام: {$pickupLocation}" : '')
                    .($deliveryLocation ? " — التوصيل: {$deliveryLocation}" : '')
                    .". يرجى القبول أو الاعتذار خلال {$deadlineMinutes} دقيقة.",
                "A new delivery task (#{$this->delivery->id}) for \"{$title}\""
                    .($qtySummary ? " ({$qtySummary})" : '')
                    .($pickupLocation ? " — Pickup: {$pickupLocation}" : '')
                    .($deliveryLocation ? " — Drop-off: {$deliveryLocation}" : '')
                    ." has been assigned to you. Please accept or decline within {$deadlineMinutes} minutes.",
            ],
        };

        return [
            'type' => 'delivery_'.$this->event,
            'category' => 'delivery',
            'delivery_id' => $this->delivery->id,
            'request_id' => $this->delivery->request_id,
            'food_id' => $food?->id,
            'food_title' => $title,
            'requested_quantity' => $qty,
            'requested_meal_equivalent' => $food?->equivalentMeals($qty),
            'unit' => $unit,
            'pickup_location' => $pickupLocation,
            'delivery_location' => $deliveryLocation,
            'acceptance_deadline_at' => $deadlineAt?->toIso8601String(),
            'acceptance_deadline_minutes' => $deadlineMinutes,
            'action_required' => $this->event === 'assigned' ? 'accept_or_decline' : null,
            'reason' => $this->reason,
            'title_ar' => $titleAr,
            'title_en' => $titleEn,
            'action_url' => $actionUrl,
            'message_ar' => $msgAr,
            'message_en' => $msgEn,
        ];
    }
}
