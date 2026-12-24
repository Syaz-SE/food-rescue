<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\HandoverOtp;
use App\Models\User;
use App\Notifications\HandoverOtpNotification;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class HandoverOtpService
{
    /**
     * Issue (or retrieve active) handover OTP bound strictly to this request and its receiving party.
     * - Self-collection (`pickup`): recipient is the beneficiary.
     * - Volunteer delivery (`delivery`): recipient is the assigned volunteer (once accepted / on_the_way).
     */
    public function issueForRequest(FoodRequest $benefit): ?HandoverOtp
    {
        $benefit->loadMissing(['food', 'beneficiary', 'delivery.volunteer']);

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

        $recipientUser?->notify(new HandoverOtpNotification($benefit, $recipientRole));

        return $otp;
    }

    /**
     * Reveal the active OTP ONLY to the authorized receiving party (beneficiary for pickup, assigned volunteer for delivery).
     */
    public function revealForRecipient(FoodRequest $benefit, User $user): array
    {
        $benefit->loadMissing(['food', 'delivery']);
        $isSelfPickupRecipient = $benefit->type === 'pickup' && $user->role === 'beneficiary' && $benefit->beneficiary_id === $user->id;
        $isDeliveryRecipient = $benefit->type === 'delivery' && $user->role === 'volunteer' && $benefit->delivery?->volunteer_id === $user->id;

        abort_unless($isSelfPickupRecipient || $isDeliveryRecipient, 403, 'You are not authorized to view this handover OTP.');
        abort_if($benefit->handover_verified_at !== null, 409, 'Food handover has already been confirmed for this request.');
        abort_unless(in_array($benefit->status, FoodRequest::RESERVED, true), 409, 'This request is not ready for handover.');

        if ($benefit->type === 'delivery') {
            abort_unless(in_array($benefit->delivery?->status, ['on_the_way'], true), 409, 'Accept the delivery assignment before viewing the handover OTP.');
        }

        $otp = $this->issueForRequest($benefit);
        abort_if(!$otp, 409, 'Handover OTP is not available for this request.');

        return [
            'request_id' => $benefit->id,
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
    public function verifyByDonor(int $requestId, string $code, User $donor, FoodAllocations $allocations): array
    {
        $foodId = FoodRequest::findOrFail($requestId)->food_id;
        $error = null;
        $updated = DB::transaction(function () use ($foodId, $requestId, $code, $donor, $allocations, &$error) {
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
                abort_unless($benefit->delivery && $benefit->delivery->status === 'on_the_way',
                    409, 'An assigned volunteer who has accepted the delivery is required before handover.');
            }

            $otp = HandoverOtp::where('request_id', $benefit->id)
                ->where('recipient_role', $expectedRole)
                ->where('recipient_user_id', $expectedRecipientId)
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$otp || $otp->expires_at->isPast()) {
                $error = ['otp' => ['No active handover OTP found or the code has expired.']];
                return null;
            }
            if ($otp->attempts >= 5) {
                $error = ['otp' => ['Too many invalid OTP attempts. Ask the recipient to refresh the code.']];
                return null;
            }
            if (!Hash::check($code, $otp->code_hash)) {
                $otp->increment('attempts');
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
            } else {
                // Scenario B: Self-collection handover confirmed directly to beneficiary -> collected & delivered!
                $allocations->receive($food, $benefit, null, true);
                $benefit->update([
                    'donor_confirmed_at' => $now,
                    'donor_confirmed_by' => $donor->id,
                    'beneficiary_confirmed_at' => $now,
                    'handover_verified_at' => $now,
                    'handover_verified_by' => $donor->id,
                    'conflict_status' => $benefit->conflict_status === 'open' ? null : $benefit->conflict_status,
                ]);
            }

            return $benefit->fresh(['food.restaurant', 'food.category', 'beneficiary.beneficiary', 'delivery.volunteer']);
        }, 3);

        return ['request' => $updated, 'errors' => $error];
    }
}
