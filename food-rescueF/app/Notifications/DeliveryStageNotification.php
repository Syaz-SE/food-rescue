<?php

namespace App\Notifications;

use App\Models\Delivery;
use App\Models\FoodRequest;

class DeliveryStageNotification extends BasePlatformNotification
{
    public function __construct(
        private readonly FoodRequest $benefitRequest,
        private readonly string $stage,
        private readonly string $recipientRole,
        private readonly ?Delivery $delivery = null,
    ) {
        $this->configureNotificationQueue();
    }

    protected function payload(object $notifiable): array
    {
        $req = $this->benefitRequest;
        $food = $req->food;
        $title = $food?->title ?? ('#'.$req->food_id);
        $deliveryId = $this->delivery?->id ?? $req->delivery?->id;
        $isSelfPickup = $req->type === 'pickup';

        $actionUrl = match ($this->recipientRole) {
            'restaurant' => '/restaurant/requests',
            'volunteer' => '/volunteer/mine',
            'admin' => '/admin/deliveries',
            default => '/my-requests',
        };

        [$type, $titleAr, $titleEn, $msgAr, $msgEn] = match ($this->stage) {
            'volunteer_accepted' => [
                'delivery_volunteer_accepted',
                'المتطوع في طريقه للاستلام',
                'Volunteer Accepted Delivery',
                "قبل المتطوع مهمة التوصيل للطلب #{$req->id} (\"{$title}\") وهو في طريقه لاستلام الطعام من المتبرع.",
                "The volunteer accepted delivery for request #{$req->id} (\"{$title}\") and is on the way to collect the food.",
            ],
            'picked_up' => [
                'delivery_picked_up',
                'تم استلام الطعام من المتبرع',
                'Food Received from Donor',
                "تم تأكيد استلام الطعام للطلب #{$req->id} (\"{$title}\") من المتبرع بنجاح.",
                "Food pickup from the donor has been confirmed for request #{$req->id} (\"{$title}\").",
            ],
            'in_delivery' => [
                'delivery_in_progress',
                'الطعام قيد التوصيل',
                'Food In Delivery',
                "الطعام الخاص بالطلب #{$req->id} (\"{$title}\") في طريقه الآن إلى المستفيد.",
                "Food for request #{$req->id} (\"{$title}\") is now in delivery to the beneficiary.",
            ],
            'delivery_ready' => [
                'delivery_ready_for_confirmation',
                'وصول الطعام وبانتظار تأكيد الاستلام',
                'Delivery Arrived — Confirmation Needed',
                "أكّد المتطوع توصيل الطعام للطلب #{$req->id} (\"{$title}\"). يرجى تأكيد الاستلام النهائي.",
                "The volunteer marked delivery for request #{$req->id} (\"{$title}\") as arrived. Please confirm final receipt.",
            ],
            'self_pickup_completed' => [
                'self_pickup_completed',
                'اكتمل تسليم الطعام بالاستلام المباشر',
                'Self-Pickup Handover Completed',
                "تم تأكيد استلام الطعام مباشرةً وإكمال الطلب #{$req->id} للتبرع \"{$title}\" بنجاح.",
                "Self-pickup food handover has been confirmed and request #{$req->id} for \"{$title}\" is now completed.",
            ],
            'completed', 'delivered' => [
                'delivery_completed',
                'اكتمل تسليم الطعام للمستفيد',
                'Delivery Completed',
                $isSelfPickup
                    ? "تم تأكيد استلام الطعام وإكمال الطلب #{$req->id} للتبرع \"{$title}\" بنجاح."
                    : "تم تأكيد تسليم الطعام للمستفيد وإكمال التوصيل للطلب #{$req->id} للتبرع \"{$title}\" بنجاح.",
                $isSelfPickup
                    ? "Final food receipt has been confirmed and request #{$req->id} for \"{$title}\" is completed."
                    : "Final food delivery to the beneficiary has been confirmed and request #{$req->id} for \"{$title}\" is completed.",
            ],
            default => [
                'delivery_stage_updated',
                'تحديث مرحلة التوصيل',
                'Delivery Stage Updated',
                "تم تحديث مرحلة التوصيل للطلب #{$req->id} للتبرع \"{$title}\".",
                "Delivery stage updated for request #{$req->id} (\"{$title}\").",
            ],
        };

        return [
            'type' => $type,
            'category' => 'delivery',
            'stage' => $this->stage,
            'request_id' => $req->id,
            'food_id' => $req->food_id,
            'delivery_id' => $deliveryId,
            'collection_type' => $req->type,
            'title_ar' => $titleAr,
            'title_en' => $titleEn,
            'message_ar' => $msgAr,
            'message_en' => $msgEn,
            'action_url' => $actionUrl,
        ];
    }
}
