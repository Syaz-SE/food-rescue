<?php

namespace App\Notifications;

use App\Models\Delivery;
use Illuminate\Notifications\Notification;

class DeliveryAssignedNotification extends Notification
{
    public function __construct(
        private Delivery $delivery,
        private string $event = 'assigned',
        private ?string $reason = null,
        private ?string $nextVolunteerName = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $title = $this->delivery->request?->food?->title ?? ('#' . $this->delivery->request_id);
        $deadline = $this->delivery->acceptance_deadline_at;
        $deadlineAr = $deadline ? ' (مهلة القبول حتى ' . $deadline->format('H:i') . ' UTC)' : '';
        $deadlineEn = $deadline ? ' (accept before ' . $deadline->format('H:i') . ' UTC)' : '';
        $nextAr = $this->nextVolunteerName ? " المتطوع المقترح التالي: {$this->nextVolunteerName}." : '';
        $nextEn = $this->nextVolunteerName ? " Next suggested volunteer: {$this->nextVolunteerName}." : '';

        return [
            'type' => 'delivery_' . $this->event,
            'delivery_id' => $this->delivery->id,
            'request_id' => $this->delivery->request_id,
            'reason' => $this->reason,
            'acceptance_deadline_at' => $deadline?->toIso8601String(),
            'next_suggested_volunteer' => $this->nextVolunteerName,
            'action_url' => in_array($this->event, ['assigned', 'timeout_volunteer'], true) ? '/volunteer/mine' : '/admin/deliveries',
            'message_ar' => match ($this->event) {
                'declined' => "اعتذر المتطوع عن مهمة التوصيل #{$this->delivery->id} (الطلب #{$this->delivery->request_id})." . ($this->reason ? " السبب: {$this->reason}." : '') . $nextAr,
                'timeout' => "انتهت مهلة قبول المتطوع لمهمة التوصيل #{$this->delivery->id} (الطلب #{$this->delivery->request_id})." . $nextAr,
                'timeout_volunteer' => "انتهت مهلة قبول مهمة التوصيل #{$this->delivery->id} للتبرع \"{$title}\" وتم سحب الإسناد تلقائيًا.",
                'accepted' => "قبل المتطوع مهمة التوصيل #{$this->delivery->id} للطلب #{$this->delivery->request_id}.",
                default => "تم إسناد مهمة توصيل جديدة إليك (#{$this->delivery->id}) للتبرع \"{$title}\"{$deadlineAr}. يرجى القبول أو الاعتذار.",
            },
            'message_en' => match ($this->event) {
                'declined' => "Volunteer declined delivery #{$this->delivery->id} (request #{$this->delivery->request_id})." . ($this->reason ? " Reason: {$this->reason}." : '') . $nextEn,
                'timeout' => "Volunteer acceptance deadline expired for delivery #{$this->delivery->id} (request #{$this->delivery->request_id})." . $nextEn,
                'timeout_volunteer' => "Your acceptance window for delivery #{$this->delivery->id} (\"{$title}\") expired and the task was unassigned.",
                'accepted' => "Volunteer accepted delivery #{$this->delivery->id} for request #{$this->delivery->request_id}.",
                default => "A new delivery task (#{$this->delivery->id}) for \"{$title}\" has been assigned to you{$deadlineEn}. Please accept or decline.",
            },
        ];
    }
}
