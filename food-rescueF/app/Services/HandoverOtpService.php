<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\HandoverOtp;
use App\Models\User;
use App\Notifications\AdminOperationalAlertNotification;
use App\Notifications\DeliveryStageNotification;
use App\Notifications\HandoverOtpNotification;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class HandoverOtpService
{
    private function issueLocked(FoodRequest $request, callable $issue): ?HandoverOtp
    {
        return DB::transaction(function () use ($request, $issue) {
            $food = Food::lockForUpdate()->findOrFail($request->food_id);
            $locked = FoodRequest::lockForUpdate()->findOrFail($request->id);
            if (!in_array($food->currentStatus(now()), Food::LIVE, true)) {
                return null;
            }
            $locked->setRelation('food', $food);

            return $issue($locked);
        }, 3);
    }

    /**
     * Issue (or retrieve active) handover OTP bound strictly to this request and its receiving party.
     * - Self-collection (`pickup`): recipient is the beneficiary.
     * - Volunteer delivery (`delivery`): recipient is the assigned volunteer (once accepted / on_the_way).
     */
    public function issueForRequest(FoodRequest $benefit): ?HandoverOtp
    {
        return $this->issueLocked($benefit, $this->issueForRequestLocked(...));
    }

    private function issueForRequestLocked(FoodRequest $benefit): ?HandoverOtp
    {
        $benefit->loadMissing(['food.restaurant', 'beneficiary', 'delivery.volunteer']);

        if (!in_array($benefit->status, FoodRequest::RESERVED, true) || $benefit->handover_verified_at !== null) {
            return null;
        }

        if ($benefit->type === 'delivery') {
            $delivery = $benefit->delivery;
            if (!$delivery || !$delivery->volunteer_id || !in_array($delivery->status, ['on_the_way'], true)) {
                return null;
            }
            $recipientRole = 'volunteer';
            $recipientUserId = $delivery->volunteer_id;
            $recipientUser = $delivery->volunteer;
        } else {
            $recipientRole = 'beneficiary';
            $recipientUserId = $benefit->beneficiary_id;
            $recipientUser = $benefit->beneficiary;
        }

        $existing = HandoverOtp::where('request_id', $benefit->id)
            ->where('stage', 'donor_handover')
            ->where('recipient_role', $recipientRole)
            ->where('recipient_user_id', $recipientUserId)
            ->whereNull('verified_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', 5)
            ->latest('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = $benefit->food?->expiry_datetime && $benefit->food->expiry_datetime->isFuture()
            ? $benefit->food->expiry_datetime->copy()->min(now()->addHours(24))
            : now()->addHours(12);

        $otp = DB::transaction(function () use ($benefit, $recipientRole, $recipientUserId, $code, $expiresAt) {
            // Delete by primary key only when unverified rows exist to avoid InnoDB supremum gap-lock deadlocks on concurrent inserts.
            $staleIds = HandoverOtp::where('request_id', $benefit->id)
                ->where('stage', 'donor_handover')
                ->whereNull('verified_at')
                ->pluck('id');
            if ($staleIds->isNotEmpty()) {
                HandoverOtp::whereIn('id', $staleIds)->delete();
            }

            return HandoverOtp::create([
                'request_id' => $benefit->id,
                'stage' => 'donor_handover',
                'recipient_role' => $recipientRole,
                'recipient_user_id' => $recipientUserId,
                'code_hash' => Hash::make($code),
                'code_encrypted' => Crypt::encryptString($code),
                'attempts' => 0,
                'expires_at' => $expiresAt,
            ]);
        }, 3);

        $dispatcher = app(NotificationDispatcher::class);
        $dispatcher->send(
            $recipientUser,
            new HandoverOtpNotification($benefit, $recipientRole, 'donor_handover', $otp->expires_at),
            dedupeKey: "otp_issued:{$benefit->id}:donor_handover:{$otp->id}:{$recipientRole}",
            eventType: 'handover_otp_issued',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );
        // Requirement 6.3 #3: Notify the donor that the handover OTP verification is active and ready.
        $dispatcher->send(
            $benefit->food?->restaurant,
            new HandoverOtpNotification($benefit, 'restaurant', 'donor_handover', $otp->expires_at),
            dedupeKey: "otp_issued:{$benefit->id}:donor_handover:{$otp->id}:restaurant",
            eventType: 'donor_handover_otp_ready',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        return $otp;
    }

    /**
     * Issue (or retrieve active) donor-held pickup OTP (Section 5 Req 3.5 & Section 6 Req 2.1):
     * Displayed to the donor and entered by the assigned volunteer to confirm pickup from donor.
     */
    public function issueDonorPickupOtp(FoodRequest $benefit): ?HandoverOtp
    {
        return $this->issueLocked($benefit, $this->issueDonorPickupOtpLocked(...));
    }

    private function issueDonorPickupOtpLocked(FoodRequest $benefit): ?HandoverOtp
    {
        $benefit->loadMissing(['food.restaurant', 'delivery']);

        if (
            $benefit->type !== 'delivery'
            || !in_array($benefit->status, FoodRequest::RESERVED, true)
            || $benefit->handover_verified_at !== null
            || !$benefit->delivery
            || $benefit->delivery->status !== 'on_the_way'
            || !$benefit->food
        ) {
            return null;
        }

        $donorId = $benefit->food->user_id;
        $existing = HandoverOtp::where('request_id', $benefit->id)
            ->where('stage', 'donor_pickup')
            ->where('recipient_role', 'restaurant')
            ->where('recipient_user_id', $donorId)
            ->whereNull('verified_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', 5)
            ->latest('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = $benefit->food->expiry_datetime && $benefit->food->expiry_datetime->isFuture()
            ? $benefit->food->expiry_datetime->copy()->min(now()->addHours(24))
            : now()->addHours(12);

        $otp = DB::transaction(function () use ($benefit, $donorId, $code, $expiresAt) {
            $staleIds = HandoverOtp::where('request_id', $benefit->id)
                ->where('stage', 'donor_pickup')
                ->whereNull('verified_at')
                ->pluck('id');
            if ($staleIds->isNotEmpty()) {
                HandoverOtp::whereIn('id', $staleIds)->delete();
            }

            return HandoverOtp::create([
                'request_id' => $benefit->id,
                'stage' => 'donor_pickup',
                'recipient_role' => 'restaurant',
                'recipient_user_id' => $donorId,
                'code_hash' => Hash::make($code),
                'code_encrypted' => Crypt::encryptString($code),
                'attempts' => 0,
                'expires_at' => $expiresAt,
            ]);
        }, 3);

        app(NotificationDispatcher::class)->send(
            $benefit->food->restaurant,
            new HandoverOtpNotification($benefit, 'restaurant', 'donor_pickup', $otp->expires_at),
            dedupeKey: "otp_issued:{$benefit->id}:donor_pickup:{$otp->id}:restaurant",
            eventType: 'donor_pickup_otp_issued',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        return $otp;
    }

    /**
     * Reveal the active donor-held pickup OTP strictly to the owning donor.
     */
    public function revealDonorPickupOtp(FoodRequest $benefit, User $donor): array
    {
        $benefit->loadMissing(['food', 'delivery']);
        abort_unless($donor->role === 'restaurant' && $benefit->food?->user_id === $donor->id, 403, 'You are not authorized to view this pickup OTP.');
        abort_if($benefit->handover_verified_at !== null, 409, 'Food handover has already been confirmed for this request.');
        abort_unless(
            $benefit->type === 'delivery' && $benefit->delivery?->status === 'on_the_way',
            409,
            'An assigned volunteer who has accepted the delivery is required before viewing the pickup OTP.'
        );
        abort_if($benefit->food->expirationCondition(now()) === 'expired', 409, 'This donation has expired.');

        $otp = $this->issueDonorPickupOtp($benefit);
        abort_if(!$otp, 409, 'Donor pickup OTP is not available for this request.');

        return [
            'request_id' => $benefit->id,
            'stage' => $otp->stage,
            'recipient_role' => $otp->recipient_role,
            'code' => Crypt::decryptString($otp->code_encrypted),
            'expires_at' => $otp->expires_at->toIso8601String(),
        ];
    }

    /**
     * Issue (or retrieve active) final delivery-receipt OTP bound strictly to this delivery request and its beneficiary.
     * Shown by the beneficiary to the assigned volunteer upon arrival, and verified by the volunteer to complete delivery.
     */
    public function issueDeliveryReceiptOtp(FoodRequest $benefit): ?HandoverOtp
    {
        return $this->issueLocked($benefit, $this->issueDeliveryReceiptOtpLocked(...));
    }

    private function issueDeliveryReceiptOtpLocked(FoodRequest $benefit): ?HandoverOtp
    {
        $benefit->loadMissing(['food', 'beneficiary', 'delivery']);

        if (
            $benefit->type !== 'delivery'
            || $benefit->status !== 'in_progress'
            || $benefit->beneficiary_confirmed_at !== null
            || !$benefit->delivery
            || !in_array($benefit->delivery->status, ['picked_up', 'in_delivery'], true)
        ) {
            return null;
        }

        $existing = HandoverOtp::where('request_id', $benefit->id)
            ->where('stage', 'beneficiary_delivery')
            ->where('recipient_role', 'beneficiary')
            ->where('recipient_user_id', $benefit->beneficiary_id)
            ->whereNull('verified_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', 5)
            ->latest('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = $benefit->food?->expiry_datetime && $benefit->food->expiry_datetime->isFuture()
            ? $benefit->food->expiry_datetime->copy()->min(now()->addHours(24))
            : now()->addHours(12);

        $otp = DB::transaction(function () use ($benefit, $code, $expiresAt) {
            $staleIds = HandoverOtp::where('request_id', $benefit->id)
                ->where('stage', 'beneficiary_delivery')
                ->whereNull('verified_at')
                ->pluck('id');
            if ($staleIds->isNotEmpty()) {
                HandoverOtp::whereIn('id', $staleIds)->delete();
            }

            return HandoverOtp::create([
                'request_id' => $benefit->id,
                'stage' => 'beneficiary_delivery',
                'recipient_role' => 'beneficiary',
                'recipient_user_id' => $benefit->beneficiary_id,
                'code_hash' => Hash::make($code),
                'code_encrypted' => Crypt::encryptString($code),
                'attempts' => 0,
                'expires_at' => $expiresAt,
            ]);
        }, 3);

        app(NotificationDispatcher::class)->send(
            $benefit->beneficiary,
            new HandoverOtpNotification($benefit, 'beneficiary', 'beneficiary_delivery', $otp->expires_at),
            dedupeKey: "otp_issued:{$benefit->id}:beneficiary_delivery:{$otp->id}:beneficiary",
            eventType: 'delivery_receipt_otp_issued',
            subjectType: 'food_request',
            subjectId: $benefit->id,
        );

        return $otp;
    }

    /**
     * Reveal the active OTP ONLY to the authorized receiving party:
     * - Self-collection (`pickup`): beneficiary views `donor_handover` OTP to show to the donor.
     * - Delivery pickup (`delivery`, `on_the_way`): assigned volunteer views `donor_handover` OTP to show to the donor.
     * - Delivery final receipt (`delivery`, `picked_up`/`in_delivery`): beneficiary views `beneficiary_delivery` OTP to show to the volunteer.
     */
    public function revealForRecipient(FoodRequest $benefit, User $user): array
    {
        $benefit->loadMissing(['food', 'delivery']);
        $isSelfPickupRecipient = $benefit->type === 'pickup' && $user->role === 'beneficiary' && $benefit->beneficiary_id === $user->id;
        $isDeliveryVolunteerRecipient = $benefit->type === 'delivery' && $user->role === 'volunteer' && $benefit->delivery?->volunteer_id === $user->id;
        $isDeliveryBeneficiaryRecipient = $benefit->type === 'delivery'
            && $user->role === 'beneficiary'
            && $benefit->beneficiary_id === $user->id
            && in_array($benefit->delivery?->status, ['picked_up', 'in_delivery', 'delivered'], true);

        abort_unless($isSelfPickupRecipient || $isDeliveryVolunteerRecipient || $isDeliveryBeneficiaryRecipient, 403, 'You are not authorized to view this handover OTP.');

        if ($isDeliveryBeneficiaryRecipient) {
            abort_if($benefit->beneficiary_confirmed_at !== null || $benefit->status === 'completed', 409, 'Food delivery receipt has already been confirmed for this request.');
            abort_unless(
                $benefit->status === 'in_progress' && in_array($benefit->delivery?->status, ['picked_up', 'in_delivery'], true),
                409,
                'The delivery receipt OTP is available after the volunteer collects the food from the donor.'
            );

            $otp = $this->issueDeliveryReceiptOtp($benefit);
            abort_if(!$otp, 409, 'Delivery receipt OTP is not available for this request.');

            return [
                'request_id' => $benefit->id,
                'stage' => $otp->stage,
                'recipient_role' => $otp->recipient_role,
                'code' => Crypt::decryptString($otp->code_encrypted),
                'expires_at' => $otp->expires_at->toIso8601String(),
            ];
        }

        abort_if($benefit->handover_verified_at !== null, 409, 'Food handover has already been confirmed for this request.');
        abort_unless(in_array($benefit->status, FoodRequest::RESERVED, true), 409, 'This request is not ready for handover.');

        if ($benefit->type === 'delivery') {
            abort_unless(in_array($benefit->delivery?->status, ['on_the_way'], true), 409, 'Accept the delivery assignment before viewing the handover OTP.');
        }

        $otp = $this->issueForRequest($benefit);
        abort_if(!$otp || (int) $otp->recipient_user_id !== $user->id, 409, 'Handover OTP is not available for this request.');

        return [
            'request_id' => $benefit->id,
            'stage' => $otp->stage,
            'recipient_role' => $otp->recipient_role,
            'code' => Crypt::decryptString($otp->code_encrypted),
            'expires_at' => $otp->expires_at->toIso8601String(),
        ];
    }

    /**
     * Donor verifies the handover OTP presented by the receiving party (volunteer or beneficiary).
     * Returns ['request' => ?FoodRequest, 'errors' => ?array] so callers inside an outer DB transaction
     * (such as EnsureDonorIsActive) can return a 422 response WITHOUT rolling back the failed-attempt counter.
     */
    public function verifyByDonor(int $requestId, string $code, User $donor, FoodAllocations $allocations, ?float $received = null, bool $final = false): array
    {
        $foodId = FoodRequest::findOrFail($requestId)->food_id;
        $error = null;
        $failedOtpAlert = null;
        $updated = DB::transaction(function () use ($foodId, $requestId, $code, $donor, $allocations, $received, $final, &$error, &$failedOtpAlert) {
            // Always lock foods before requests to match canonical lock order across all endpoints.
            $food = Food::lockForUpdate()->findOrFail($foodId);
            $benefit = FoodRequest::with(['food', 'delivery'])->lockForUpdate()->findOrFail($requestId);

            abort_unless($donor->role === 'restaurant' && $food->user_id === $donor->id, 403, 'Not your donation.');
            abort_if($benefit->handover_verified_at !== null, 409, 'Food handover has already been confirmed for this request.');
            abort_unless(in_array($benefit->status, FoodRequest::RESERVED, true), 409, 'This request is not eligible for handover.');
            abort_if($food->expirationCondition(now()) === 'expired', 409, 'Cannot confirm handover for an expired donation.');

            $expectedRole = $benefit->type === 'delivery' ? 'volunteer' : 'beneficiary';
            $expectedRecipientId = $benefit->type === 'delivery' ? $benefit->delivery?->volunteer_id : $benefit->beneficiary_id;

            if ($benefit->type === 'delivery') {
                abort_unless($benefit->status === 'in_progress' && $benefit->delivery && $benefit->delivery->status === 'on_the_way',
                    409, 'An assigned volunteer who has accepted the delivery is required before handover.');
            }

            $otp = HandoverOtp::where('request_id', $benefit->id)
                ->where('stage', 'donor_handover')
                ->where('recipient_role', $expectedRole)
                ->where('recipient_user_id', $expectedRecipientId)
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$otp || $otp->expires_at->lte(now())) {
                $error = ['otp' => ['No active handover OTP found or the code has expired.']];
                return null;
            }
            if ($otp->attempts >= 5) {
                $error = ['otp' => ['Too many invalid OTP attempts. Ask the recipient to refresh the code.']];
                return null;
            }
            if (!Hash::check($code, $otp->code_hash)) {
                $otp->increment('attempts');
                $attempts = (int) $otp->fresh()->attempts;
                if ($attempts >= (int) config('notifications.otp_failure_alert_threshold', 3)) {
                    $failedOtpAlert = [
                        'otp_id' => $otp->id,
                        'request_id' => $benefit->id,
                        'food_id' => $food->id,
                        'food_title' => $food->title,
                        'stage' => 'donor_handover',
                        'attempts' => $attempts,
                        'actor_role' => 'restaurant',
                    ];
                }
                $error = ['otp' => ['The handover OTP code is incorrect.']];
                return null;
            }

            $now = now();
            $otp->update([
                'verified_at' => $now,
                'verified_by' => $donor->id,
            ]);

            if ($benefit->type === 'delivery') {
                // Scenario A: Volunteer delivery handover confirmed -> delivery transitions to picked_up & collected_quantity updates!
                $delivery = Delivery::lockForUpdate()->findOrFail($benefit->delivery->id);
                $prevStatus = $benefit->status;
                $allocations->recordCollection($food, $benefit);
                $delivery->update([
                    'status' => 'picked_up',
                    'picked_up_at' => $now,
                ]);
                $benefit->update([
                    'status' => 'in_progress',
                    'donor_confirmed_at' => $now,
                    'donor_confirmed_by' => $donor->id,
                    'volunteer_confirmed_pickup_at' => $now,
                    'handover_verified_at' => $now,
                    'handover_verified_by' => $donor->id,
                    'conflict_status' => $benefit->conflict_status === 'open' ? null : $benefit->conflict_status,
                ]);
                $benefit->handoverOtps()->where('stage', 'donor_pickup')->whereNull('verified_at')->delete();
                RequestAuditLogger::record($benefit, 'pickup_otp_verified', $prevStatus, 'in_progress', $donor, 'Donor verified volunteer handover OTP', ['delivery_id' => $delivery->id]);
            } else {
                // Scenario B: Self-collection handover confirmed directly to beneficiary -> collected & delivered!
                $prevStatus = $benefit->status;
                $allocations->receive($food, $benefit, $received, $final);
                if ($benefit->status !== 'completed') {
                    RequestAuditLogger::record($benefit, 'partial_pickup', $prevStatus, $benefit->status, $donor, 'Partial pickup verified by OTP.', ['received' => $received]);
                    return $benefit->fresh(['food.restaurant', 'beneficiary', 'delivery']);
                }
                $benefit->update([
                    'donor_confirmed_at' => $now,
                    'donor_confirmed_by' => $donor->id,
                    'beneficiary_confirmed_at' => $now,
                    'handover_verified_at' => $now,
                    'handover_verified_by' => $donor->id,
                    'conflict_status' => $benefit->conflict_status === 'open' ? null : $benefit->conflict_status,
                ]);
                RequestAuditLogger::record($benefit, 'self_pickup_otp_verified', $prevStatus, 'completed', $donor, 'Donor verified beneficiary self-pickup OTP');
            }

            return $benefit->fresh(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer']);
        }, 3);

        $dispatcher = app(NotificationDispatcher::class);
        if ($failedOtpAlert !== null) {
            $threshold = (int) config('notifications.otp_failure_alert_threshold', 3);
            $alertBucket = $failedOtpAlert['attempts'] >= 5 ? 'lockout' : "threshold_{$threshold}";
            $dispatcher->sendToAdmins(
                new AdminOperationalAlertNotification('otp_verification_failures', $failedOtpAlert),
                dedupeKey: "otp_failures:{$failedOtpAlert['otp_id']}:{$alertBucket}",
                eventType: 'otp_verification_failures',
                subjectType: 'food_request',
                subjectId: $failedOtpAlert['request_id'],
            );
        }

        if ($updated) {
            if ($updated->type === 'delivery') {
                // Notify donor, beneficiary, and volunteer that food pickup from donor succeeded.
                $dispatcher->send(
                    $updated->food?->restaurant,
                    new DeliveryStageNotification($updated, 'picked_up', 'restaurant', $updated->delivery),
                    dedupeKey: "delivery_stage:{$updated->id}:picked_up:restaurant",
                    eventType: 'delivery_picked_up',
                    subjectType: 'food_request',
                    subjectId: $updated->id,
                );
                $dispatcher->send(
                    $updated->beneficiary,
                    new DeliveryStageNotification($updated, 'picked_up', 'beneficiary', $updated->delivery),
                    dedupeKey: "delivery_stage:{$updated->id}:picked_up:beneficiary",
                    eventType: 'delivery_picked_up',
                    subjectType: 'food_request',
                    subjectId: $updated->id,
                );
                $dispatcher->send(
                    $updated->delivery?->volunteer,
                    new DeliveryStageNotification($updated, 'picked_up', 'volunteer', $updated->delivery),
                    dedupeKey: "delivery_stage:{$updated->id}:picked_up:volunteer",
                    eventType: 'delivery_picked_up',
                    subjectType: 'food_request',
                    subjectId: $updated->id,
                );
                $this->issueDeliveryReceiptOtp($updated);
            } elseif ($updated->status === 'completed') {
                // Self-pickup: notify donor and beneficiary ONLY (no volunteer notifications).
                $dispatcher->send(
                    $updated->food?->restaurant,
                    new DeliveryStageNotification($updated, 'self_pickup_completed', 'restaurant'),
                    dedupeKey: "delivery_stage:{$updated->id}:completed:restaurant",
                    eventType: 'self_pickup_completed',
                    subjectType: 'food_request',
                    subjectId: $updated->id,
                );
                $dispatcher->send(
                    $updated->beneficiary,
                    new DeliveryStageNotification($updated, 'self_pickup_completed', 'beneficiary'),
                    dedupeKey: "delivery_stage:{$updated->id}:completed:beneficiary",
                    eventType: 'self_pickup_completed',
                    subjectType: 'food_request',
                    subjectId: $updated->id,
                );
            }
        }

        return ['request' => $updated, 'errors' => $error];
    }

    /**
     * Volunteer verifies the final delivery-receipt OTP presented by the beneficiary upon food delivery.
     * Atomically completes the delivery and benefit request with canonical `foods -> requests -> deliveries` lock order.
     */
    public function verifyDeliveryReceipt(int $deliveryId, string $code, User $actor, FoodAllocations $allocations, ?float $received = null, bool $final = false): array
    {
        $initial = Delivery::with('request')->findOrFail($deliveryId);
        $error = null;
        $failedOtpAlert = null;

        $updated = DB::transaction(function () use ($initial, $code, $actor, $allocations, $received, $final, &$error, &$failedOtpAlert) {
            // Canonical lock order: foods -> requests -> deliveries
            $food = Food::lockForUpdate()->findOrFail($initial->request->food_id);
            $benefit = FoodRequest::with(['food', 'delivery'])->lockForUpdate()->findOrFail($initial->request_id);
            $delivery = Delivery::lockForUpdate()->findOrFail($initial->id);

            $dualConfirmation = $actor->role === 'beneficiary' && $benefit->beneficiary_id === $actor->id
                && $benefit->volunteer_confirmed_delivery_at !== null && $benefit->conflict_status === 'open';
            abort_unless($dualConfirmation || ($actor->role === 'volunteer' && $delivery->volunteer_id === $actor->id), 403, 'Not your delivery.');
            abort_unless($benefit->type === 'delivery' && $benefit->status === 'in_progress', 409, 'This delivery request is not eligible for delivery confirmation.');
            abort_unless(in_array($delivery->status, ['picked_up', 'in_delivery'], true), 409, 'Food must be picked up before confirming delivery to the beneficiary.');
            abort_if($food->expirationCondition(now()) === 'expired', 409, 'Cannot confirm delivery for an expired donation.');

            $otp = HandoverOtp::where('request_id', $benefit->id)
                ->where('stage', 'beneficiary_delivery')
                ->where('recipient_role', 'beneficiary')
                ->where('recipient_user_id', $benefit->beneficiary_id)
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$otp || $otp->expires_at->lte(now())) {
                $error = ['otp' => ['No active delivery receipt OTP found or the code has expired.']];
                return null;
            }
            if ($otp->attempts >= 5) {
                $error = ['otp' => ['Too many invalid OTP attempts. Ask the beneficiary to refresh the code.']];
                return null;
            }
            if (!Hash::check($code, $otp->code_hash)) {
                $otp->increment('attempts');
                $attempts = (int) $otp->fresh()->attempts;
                if ($attempts >= (int) config('notifications.otp_failure_alert_threshold', 3)) {
                    $failedOtpAlert = [
                        'otp_id' => $otp->id,
                        'request_id' => $benefit->id,
                        'food_id' => $food->id,
                        'food_title' => $food->title,
                        'stage' => 'beneficiary_delivery',
                        'attempts' => $attempts,
                        'actor_role' => $actor->role,
                    ];
                }
                $error = ['otp' => ['The delivery receipt OTP code is incorrect.']];
                return null;
            }

            $now = now();
            $otp->update([
                'verified_at' => $now,
                'verified_by' => $actor->id,
            ]);

            $prevStatus = $benefit->status;
            $allocations->receive($food, $benefit, $received, $final);
            if ($benefit->status !== 'completed') {
                RequestAuditLogger::record($benefit, 'partial_delivery', $prevStatus, $benefit->status, $actor, 'Partial delivery verified by OTP.', ['received' => $received]);
                return $delivery->fresh(['request.food.restaurant', 'request.beneficiary', 'volunteer']);
            }
            $benefit->update([
                'volunteer_confirmed_delivery_at' => $now,
                'beneficiary_confirmed_at' => $now,
                'conflict_status' => $benefit->conflict_status === 'open' ? null : $benefit->conflict_status,
            ]);
            $delivery->update([
                'status' => 'delivered',
                'delivered_at' => $now,
            ]);
            RequestAuditLogger::record($benefit, 'delivery_otp_verified', $prevStatus, 'completed', $actor, 'Delivery receipt verified by OTP', ['delivery_id' => $delivery->id]);

            return $delivery->fresh(['request.food.restaurant', 'request.food.donorOrganization', 'request.beneficiary.beneficiary', 'volunteer']);
        }, 3);

        $dispatcher = app(NotificationDispatcher::class);
        if ($failedOtpAlert !== null) {
            $threshold = (int) config('notifications.otp_failure_alert_threshold', 3);
            $alertBucket = $failedOtpAlert['attempts'] >= 5 ? 'lockout' : "threshold_{$threshold}";
            $dispatcher->sendToAdmins(
                new AdminOperationalAlertNotification('otp_verification_failures', $failedOtpAlert),
                dedupeKey: "otp_failures:{$failedOtpAlert['otp_id']}:{$alertBucket}",
                eventType: 'otp_verification_failures',
                subjectType: 'food_request',
                subjectId: $failedOtpAlert['request_id'],
            );
        }

        if ($updated && $updated->status === 'delivered' && $updated->request) {
            $req = $updated->request;
            foreach ([
                ['user' => $req->food?->restaurant, 'role' => 'restaurant'],
                ['user' => $req->beneficiary, 'role' => 'beneficiary'],
                ['user' => $updated->volunteer, 'role' => 'volunteer'],
            ] as $target) {
                $dispatcher->send(
                    $target['user'],
                    new DeliveryStageNotification($req, 'completed', $target['role'], $updated),
                    dedupeKey: "delivery_stage:{$req->id}:completed:{$target['role']}",
                    eventType: 'delivery_completed',
                    subjectType: 'food_request',
                    subjectId: $req->id,
                );
            }
        }

        return ['delivery' => $updated, 'errors' => $error];
    }

    /**
     * Volunteer verifies the donor's 6-digit pickup OTP (Section 5 Req 3.5 & Section 6 Req 2.1/2.2).
     * Atomically transitions delivery to `picked_up`, updates collected_quantity, and issues delivery receipt OTP.
     */
    public function verifyPickupByVolunteer(int $deliveryId, string $code, User $volunteer, FoodAllocations $allocations): array
    {
        $initial = Delivery::with('request')->findOrFail($deliveryId);
        $error = null;
        $failedOtpAlert = null;

        $updated = DB::transaction(function () use ($initial, $code, $volunteer, $allocations, &$error, &$failedOtpAlert) {
            $food = Food::lockForUpdate()->findOrFail($initial->request->food_id);
            $benefit = FoodRequest::with(['food.restaurant', 'beneficiary', 'delivery'])->lockForUpdate()->findOrFail($initial->request_id);
            $delivery = Delivery::lockForUpdate()->findOrFail($initial->id);

            abort_unless($volunteer->role === 'volunteer' && $delivery->volunteer_id === $volunteer->id, 403, 'Not your delivery.');
            abort_if($benefit->handover_verified_at !== null, 409, 'Food pickup has already been confirmed for this request.');
            abort_unless($benefit->type === 'delivery' && $benefit->status === 'in_progress' && $delivery->status === 'on_the_way', 409, 'This delivery is not ready for donor pickup verification.');
            abort_if($food->expirationCondition(now()) === 'expired', 409, 'Cannot confirm pickup for an expired donation.');

            $otp = HandoverOtp::where('request_id', $benefit->id)
                ->where('stage', 'donor_pickup')
                ->where('recipient_role', 'restaurant')
                ->where('recipient_user_id', $food->user_id)
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$otp || $otp->expires_at->lte(now())) {
                $error = ['otp' => ['No active donor pickup OTP found or the code has expired.']];
                return null;
            }
            if ($otp->attempts >= 5) {
                $error = ['otp' => ['Too many invalid OTP attempts. Ask the donor to refresh the code.']];
                return null;
            }
            if (!Hash::check($code, $otp->code_hash)) {
                $otp->increment('attempts');
                $attempts = (int) $otp->fresh()->attempts;
                if ($attempts >= (int) config('notifications.otp_failure_alert_threshold', 3)) {
                    $failedOtpAlert = [
                        'otp_id' => $otp->id,
                        'request_id' => $benefit->id,
                        'food_id' => $food->id,
                        'food_title' => $food->title,
                        'stage' => 'donor_pickup',
                        'attempts' => $attempts,
                        'actor_role' => 'volunteer',
                    ];
                }
                $error = ['otp' => ['The donor pickup OTP code is incorrect.']];
                return null;
            }

            $now = now();
            $prevStatus = $benefit->status;
            $otp->update([
                'verified_at' => $now,
                'verified_by' => $volunteer->id,
            ]);
            $benefit->handoverOtps()->where('stage', 'donor_handover')->whereNull('verified_at')->delete();

            $allocations->recordCollection($food, $benefit);
            $delivery->update([
                'status' => 'picked_up',
                'picked_up_at' => $now,
            ]);
            $benefit->update([
                'status' => 'in_progress',
                'donor_confirmed_at' => $now,
                'donor_confirmed_by' => $food->user_id,
                'volunteer_confirmed_pickup_at' => $now,
                'handover_verified_at' => $now,
                'handover_verified_by' => $volunteer->id,
                'conflict_status' => $benefit->conflict_status === 'open' ? null : $benefit->conflict_status,
            ]);

            RequestAuditLogger::record($benefit, 'pickup_otp_verified', $prevStatus, 'in_progress', $volunteer, 'Volunteer verified donor pickup OTP', ['delivery_id' => $delivery->id]);

            return $delivery->fresh(['request.food.restaurant', 'request.food.donorOrganization', 'request.beneficiary.beneficiary', 'volunteer']);
        }, 3);

        $dispatcher = app(NotificationDispatcher::class);
        if ($failedOtpAlert !== null) {
            $threshold = (int) config('notifications.otp_failure_alert_threshold', 3);
            $alertBucket = $failedOtpAlert['attempts'] >= 5 ? 'lockout' : "threshold_{$threshold}";
            $dispatcher->sendToAdmins(
                new AdminOperationalAlertNotification('otp_verification_failures', $failedOtpAlert),
                dedupeKey: "otp_failures:{$failedOtpAlert['otp_id']}:{$alertBucket}",
                eventType: 'otp_verification_failures',
                subjectType: 'food_request',
                subjectId: $failedOtpAlert['request_id'],
            );
        }

        if ($updated && $updated->request) {
            $req = $updated->request->fresh(['food.restaurant', 'beneficiary', 'delivery']);
            foreach ([
                ['user' => $req->food?->restaurant, 'role' => 'restaurant'],
                ['user' => $req->beneficiary, 'role' => 'beneficiary'],
                ['user' => $updated->volunteer, 'role' => 'volunteer'],
            ] as $target) {
                $dispatcher->send(
                    $target['user'],
                    new DeliveryStageNotification($req, 'picked_up', $target['role'], $updated),
                    dedupeKey: "delivery_stage:{$req->id}:picked_up:{$target['role']}",
                    eventType: 'delivery_picked_up',
                    subjectType: 'food_request',
                    subjectId: $req->id,
                );
            }
            $this->issueDeliveryReceiptOtp($req);
        }

        return ['delivery' => $updated, 'errors' => $error];
    }
}
