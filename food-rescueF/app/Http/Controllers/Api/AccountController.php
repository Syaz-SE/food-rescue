<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\PhoneChangeOtp;
use App\Models\User;
use App\Notifications\PhoneChangeOtpNotification;
use App\Services\NotificationDispatcher;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function update(Request $request)
    {
        $user = $request->user();
        abort_if($user->is_deleted, 403, 'Account disabled');

        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];

        // Allow passing unchanged phone (e.g. from clients that serialize full form) while requiring OTP for changes.
        if ($request->has('phone')) {
            $incomingPhone = PhoneNumber::normalize(is_string($request->input('phone')) ? $request->input('phone') : null);
            if ($incomingPhone !== $user->phone) {
                throw ValidationException::withMessages([
                    'phone' => 'Changing your phone number requires OTP verification.',
                ]);
            }
            $rules['phone'] = ['sometimes', 'string', 'max:50'];
        }

        if (!$user->isAdmin()) {
            if (is_string($request->input('email'))) {
                $trimmed = trim($request->input('email'));
                $request->merge(['email' => $trimmed === '' ? null : strtolower($trimmed)]);
            }
            $rules['email'] = [
                'sometimes', 'bail', 'nullable', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($user),
            ];
            $adminEmail = strtolower((string) env('ADMIN_EMAIL', 'admin@gmail.com'));
            if ($adminEmail !== strtolower((string) $user->email)) {
                $rules['email'][] = Rule::notIn([$adminEmail]);
            }
        }

        $this->validateFields($request, array_keys($rules));
        $data = $request->validate($rules);

        DB::transaction(function () use ($user, $data) {
            if (array_key_exists('name', $data)) {
                $user->full_name = $data['name'];
            }
            if (array_key_exists('email', $data)) {
                $user->email = $data['email'];
            }
            if (array_key_exists('address', $data)) {
                $user->address = $data['address'];
            }

            try {
                $user->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
            }

            // Sync self-service address to beneficiary or volunteer profile without altering verified sensitive fields.
            if (array_key_exists('address', $data)) {
                if ($user->role === 'beneficiary' && ($profile = $user->beneficiary()->first())) {
                    $profile->update(['address' => $data['address']]);
                } elseif ($user->role === 'volunteer' && ($profile = $user->volunteer()->first())) {
                    $profile->update(['address' => $data['address']]);
                }
            }
        });

        return new UserResource($user->refresh());
    }

    /**
     * Request a 6-digit OTP to verify a new phone number (strictly for phone changes, NOT password recovery).
     */
    public function requestPhoneChangeOtp(Request $request)
    {
        $user = $request->user();
        abort_if($user->is_deleted, 403, 'Account disabled');

        if (is_string($request->input('new_phone'))) {
            $request->merge(['new_phone' => PhoneNumber::normalize($request->input('new_phone'))]);
        }

        $data = $request->validate([
            'new_phone' => [
                'required',
                'string',
                'max:50',
                'regex:' . PhoneNumber::REGEX,
                Rule::notIn([$user->phone]),
                Rule::unique('users', 'phone')->ignore($user),
            ],
        ]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(10);

        DB::transaction(function () use ($user, $data, $code, $expiresAt) {
            // Delete by primary key only when stale rows exist to avoid InnoDB supremum gap-lock deadlocks.
            $staleIds = PhoneChangeOtp::where('user_id', $user->id)
                ->whereNull('verified_at')
                ->pluck('id');
            if ($staleIds->isNotEmpty()) {
                PhoneChangeOtp::whereIn('id', $staleIds)->delete();
            }

            PhoneChangeOtp::create([
                'user_id' => $user->id,
                'new_phone' => $data['new_phone'],
                'code_hash' => Hash::make($code),
                'attempts' => 0,
                'expires_at' => $expiresAt,
            ]);
        }, 3);

        app(NotificationDispatcher::class)->send(
            $user,
            new PhoneChangeOtpNotification($data['new_phone'], $code),
        );

        return response()->json([
            'ok' => true,
            'new_phone' => $data['new_phone'],
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    /**
     * Verify the phone-change OTP and update the user's phone number.
     */
    public function verifyPhoneChangeOtp(Request $request)
    {
        $user = $request->user();
        abort_if($user->is_deleted, 403, 'Account disabled');

        if (is_string($request->input('new_phone'))) {
            $request->merge(['new_phone' => PhoneNumber::normalize($request->input('new_phone'))]);
        }

        $data = $request->validate([
            'new_phone' => ['required', 'string', 'max:50', 'regex:' . PhoneNumber::REGEX],
            'code' => ['required', 'string', 'size:6'],
        ]);

        $error = null;
        $updated = DB::transaction(function () use ($user, $data, &$error) {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($account->is_deleted, 403, 'Account disabled');

            $otp = PhoneChangeOtp::where('user_id', $account->id)
                ->where('new_phone', $data['new_phone'])
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$otp || $otp->expires_at->isPast()) {
                $error = ['code' => ['The verification code is invalid or has expired.']];
                return null;
            }
            if ($otp->attempts >= 5) {
                $error = ['code' => ['Too many invalid attempts. Request a new code.']];
                return null;
            }
            if (!Hash::check($data['code'], $otp->code_hash)) {
                // Commit the attempt increment instead of rolling it back so brute-force lockout is enforced.
                $otp->increment('attempts');
                $error = ['code' => ['The verification code is incorrect.']];
                return null;
            }

            if (User::where('phone', $data['new_phone'])->where('id', '!=', $account->id)->exists()) {
                $error = ['new_phone' => [__('validation.unique', ['attribute' => 'phone'])]];
                return null;
            }

            $otp->update(['verified_at' => now()]);
            $account->phone = $data['new_phone'];
            $account->save();

            if ($account->role === 'beneficiary' && ($profile = $account->beneficiary()->first())) {
                $profile->update(['phone_number' => $data['new_phone']]);
            } elseif ($account->role === 'volunteer' && ($profile = $account->volunteer()->first())) {
                $profile->update(['phone_number' => $data['new_phone']]);
            }

            return $account->fresh();
        });

        if ($error !== null) {
            // Return 422 response directly (instead of throwing) so EnsureDonorIsActive's outer DB::transaction commits attempt increments.
            $firstMessage = collect($error)->flatten()->first() ?? 'Verification failed.';
            return response()->json([
                'message' => $firstMessage,
                'errors' => $error,
            ], 422);
        }

        return new UserResource($updated);
    }

    public function updateVolunteerAvailability(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'volunteer', 403);
        $data = $request->validate([
            'availability_status' => ['required', Rule::in(['available', 'unavailable'])],
        ]);

        $profile = $user->volunteer()->firstOrNew();
        $profile->availability_status = $data['availability_status'];
        $profile->save();

        return new UserResource($user->fresh());
    }

    public function changePassword(Request $request)
    {
        $user = $request->user();
        abort_if($user->is_deleted, 403, 'Account disabled');
        $this->validateFields($request, ['current_password', 'password', 'password_confirmation']);

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['bail', 'required', 'string', 'min:6', 'confirmed', function ($attribute, $value, $fail) {
                if (Hash::getDefaultDriver() === 'bcrypt' && (strlen($value) > 72 || str_contains($value, "\0"))) {
                    $fail('The password must be at most 72 bytes and cannot contain null characters.');
                }
            }],
        ]);

        $passwordHash = DB::transaction(function () use ($user, $data) {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($account->is_deleted, 403, 'Account disabled');

            if (!Hash::check($data['current_password'], $account->password)) {
                throw ValidationException::withMessages(['current_password' => __('validation.current_password')]);
            }
            if (Hash::check($data['password'], $account->password)) {
                throw ValidationException::withMessages(['password' => __('validation.different', [
                    'attribute' => 'new password', 'other' => 'current password',
                ])]);
            }

            $account->password = Hash::make($data['password']);
            $account->save();

            return $account->password;
        });

        // Keep the authenticated model current for Sanctum's session middleware.
        $user->password = $passwordHash;

        return response()->noContent();
    }

    private function validateFields(Request $request, array $allowed): void
    {
        if (array_diff(array_keys($request->all()), $allowed)) {
            throw ValidationException::withMessages(['account' => 'The request contains fields that cannot be updated.']);
        }
    }
}
