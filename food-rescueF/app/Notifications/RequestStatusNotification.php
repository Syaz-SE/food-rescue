<?php

namespace App\Notifications;

use App\Models\Food;
use App\Models\FoodRequest;

class RequestStatusNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly ?FoodRequest $benefitRequest,
        private readonly string $event,
        private readonly string $recipientRole = 'beneficiary',
        private readonly ?Food $food = null,
        private readonly array $extra = [],
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $req = $this->benefitRequest;
        $food = $this->food ?? $req?->food;
        $title = $food?->title ?? ($req ? '#'.$req->food_id : '#'.($food?->id ?? ''));
        $reqId = $req?->id;
        $foodId = $food?->id ?? $req?->food_id;
        $qty = $req?->requested_quantity;
        $unit = $req?->unit;
        $qtyText = $qty !== null ? rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.').($unit ? ' '.$unit : '') : null;

        return match ($this->event) {
            'under_review' => [
                'type' => 'request_under_review',
                'category' => 'request',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'status' => 'pending',
                'title_ar' => 'طلب الاستفادة قيد المراجعة',
                'title_en' => 'Benefit Request Under Review',
                'message_ar' => "تم استلام طلب الاستفادة رقم #{$reqId} للتبرع \"{$title}\" وهو الآن قيد المراجعة.",
                'message_en' => "Your benefit request #{$reqId} for \"{$title}\" has been received and is currently under review.",
                'action_url' => '/my-requests',
            ],
            'donor_request_approved' => [
                'type' => 'donor_request_approved',
                'category' => 'donation',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'collection_type' => $req?->type,
                'auto_approved' => (bool) ($this->extra['auto_approved'] ?? false),
                'requested_quantity' => $qty,
                'unit' => $unit,
                'title_ar' => 'تم اعتماد طلب استفادة لتبرعك',
                'title_en' => 'Benefit Request Approved for Your Donation',
                'message_ar' => ($this->extra['auto_approved'] ?? false)
                    ? "تمت الموافقة التلقائية العاجلة على طلب استفادة (#{$reqId}) للتبرع \"{$title}\"".($qtyText ? " ({$qtyText})" : '').'.'
                    : "تم اعتماد طلب استفادة (#{$reqId}) للتبرع \"{$title}\"".($qtyText ? " ({$qtyText})" : '').'.',
                'message_en' => ($this->extra['auto_approved'] ?? false)
                    ? "An urgent benefit request (#{$reqId}) for your donation \"{$title}\"".($qtyText ? " ({$qtyText})" : '').' was automatically approved.'
                    : "A benefit request (#{$reqId}) for your donation \"{$title}\"".($qtyText ? " ({$qtyText})" : '').' has been approved.',
                'action_url' => '/restaurant/requests',
            ],
            'donor_volunteer_assigned' => [
                'type' => 'donor_volunteer_assigned',
                'category' => 'delivery',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'delivery_id' => $this->extra['delivery_id'] ?? null,
                'volunteer_name' => $this->extra['volunteer_name'] ?? null,
                'title_ar' => 'تم تعيين متطوع لاستلام التبرع',
                'title_en' => 'Volunteer Assigned for Food Collection',
                'message_ar' => "تم تعيين المتطوع لاستلام وتوصيل التبرع \"{$title}\" (الطلب #{$reqId}).",
                'message_en' => "A volunteer has been assigned to collect and deliver your donation \"{$title}\" (request #{$reqId}).",
                'action_url' => '/restaurant/requests',
            ],
            'beneficiary_volunteer_assigned' => [
                'type' => 'beneficiary_volunteer_assigned',
                'category' => 'delivery',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'delivery_id' => $this->extra['delivery_id'] ?? null,
                'title_ar' => 'تم تعيين متطوع لتوصيل طلبك',
                'title_en' => 'Volunteer Assigned to Deliver Your Request',
                'message_ar' => "تم تعيين متطوع لتوصيل طلبك #{$reqId} للتبرع \"{$title}\".",
                'message_en' => "A volunteer has been assigned to deliver your request #{$reqId} for \"{$title}\".",
                'action_url' => '/my-requests',
            ],
            'donation_status_changed' => [
                'type' => 'donation_status_changed',
                'category' => 'donation',
                'food_id' => $foodId,
                'status' => $this->extra['status'] ?? $food?->status,
                'remaining_quantity' => $food?->remaining_quantity,
                'unit' => $food?->unit,
                'title_ar' => 'تحديث حالة التبرع',
                'title_en' => 'Donation Status Updated',
                'message_ar' => $this->extra['message_ar'] ?? "تم تحديث حالة التبرع \"{$title}\" إلى ({$food?->status}).",
                'message_en' => $this->extra['message_en'] ?? "Status for donation \"{$title}\" has changed to ({$food?->status}).",
                'action_url' => '/restaurant/listings',
            ],
            default => [
                'type' => 'request_status_updated',
                'category' => 'request',
                'request_id' => $reqId,
                'food_id' => $foodId,
                'title_ar' => 'تحديث حالة الطلب',
                'title_en' => 'Request Status Updated',
                'message_ar' => "تم تحديث حالة الطلب #{$reqId} للتبرع \"{$title}\".",
                'message_en' => "Status updated for request #{$reqId} (\"{$title}\").",
                'action_url' => $this->recipientRole === 'restaurant' ? '/restaurant/requests' : '/my-requests',
            ],
        };
    }
}
