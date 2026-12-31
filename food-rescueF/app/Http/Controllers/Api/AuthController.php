<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Beneficiary;
use App\Models\DonorOrganization;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Models\Volunteer;
use App\Notifications\PasswordResetOtpNotification;
use App\Services\NotificationDispatcher;
use App\Services\TermsService;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    /**
     * Public registration. Phone is required & unique; email is optional.
     * Admin role is NEVER allowed here.
     */
    public function register(Request $request, TermsService $termsService)
    {
        if (is_string($request->input('email'))) {
            $trimmedEmail = trim($request->input('email'));
            $request->merge(['email' => $trimmedEmail === '' ? null : strtolower($trimmedEmail)]);
        }
        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => PhoneNumber::normalize($request->input('phone'))]);
        }

        $adminEmail = strtolower((string) env('ADMIN_EMAIL', ''));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:50', 'regex:' . PhoneNumber::REGEX, 'unique:users,phone'],
            'email' => ['nullable', 'email', 'max:255', Rule::notIn([$adminEmail]), 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'role' => ['required', Rule::in(['restaurant', 'beneficiary', 'volunteer'])],
        ] + TermsService::acceptanceRules());

        $user = DB::transaction(function () use ($data, $termsService) {
            $user = User::create([
                'full_name' => $data['name'],
                'email' => $data['email'] ?? null,
                'password' => Hash::make($data['password']),
                'phone' => $data['phone'],
                'role' => $data['role'],
                'is_deleted' => false,
            ]);

            $termsService->recordAcceptance($user, $data['policy_version']);
            if ($user->role === 'beneficiary') {
                $user->beneficiary()->forceCreate(['review_status' => Beneficiary::INCOMPLETE]);
            } elseif ($user->role === 'volunteer') {
                $user->volunteer()->forceCreate([
                    'full_name' => $user->full_name,
                    'phone_number' => $user->phone,
                    'review_status' => Volunteer::INCOMPLETE,
                    'availability_status' => 'available',
                ]);
            }

            return $user->fresh();
        });

        if ($user->role === 'restaurant') {
            return response()->json(['registration' => DonorOrganization::registration(null) + ['role' => 'restaurant']], 201);
        }
        if ($user->role === 'beneficiary') {
            return response()->json(['registration' => $user->beneficiary->registration() + ['role' => 'beneficiary']], 201);
        }

        return response()->json(['registration' => $user->volunteer->registration()], 201);
    }

    /**
     * Login using phone number or email address + password.
     * Supports `identifier` (preferred) or legacy `email` field.
     */
    public function login(Request $request)
    {
        $data = $request->validate([
            'identifier' => ['required_without:email', 'nullable', 'string', 'max:255'],
            'email' => ['required_without:identifier', 'nullable', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $rawIdentifier = trim((string) ($data['identifier'] ?? $data['email'] ?? ''));
        $emailLookup = strtolower($rawIdentifier);
        $phoneLookup = PhoneNumber::normalize($rawIdentifier);
        $password = $data['password'];

        $user = User::withTrashed()
            ->where(function ($q) use ($emailLookup, $phoneLookup) {
                $q->where('email', $emailLookup);
                if ($phoneLookup !== null) {
                    $q->orWhere('phone', $phoneLookup);
                }
            })
            ->first();

        $adminEmail = strtolower((string) env('ADMIN_EMAIL', ''));
        $adminPassword = (string) env('ADMIN_PASSWORD', '');
        if (!$user && $adminEmail !== '' && $adminPassword !== '' && $emailLookup === $adminEmail && hash_equals($adminPassword, $password)) {
            $adminPhone = PhoneNumber::normalize((string) env('ADMIN_PHONE', '+967700000001')) ?? '+967700000001';
            if (User::withTrashed()->where('phone', $adminPhone)->exists()) {
                $suffix = 1;
                do {
                    $adminPhone = '+96770000' . str_pad((string) (++$suffix), 4, '0', STR_PAD_LEFT);
                } while (User::withTrashed()->where('phone', $adminPhone)->exists());
            }
            $user = User::withTrashed()->firstOrCreate(
                ['email' => $adminEmail],
                [
                    'full_name' => 'Platform Admin',
                    'password' => Hash::make($adminPassword),
                    'phone' => $adminPhone,
                    'role' => 'admin',
                    'is_deleted' => false,
                ]
            );
        }

        if (!$user || !Hash::check($password, $user->password)) {
            return response()->json(['detail' => 'Invalid credentials'], 401);
        }
        if ($user->trashed() || $user->is_deleted) {
            return response()->json([
                'detail' => 'Account suspended or disabled',
                'account_status' => 'suspended',
            ], 403);
        }
        // Only the configured admin identity can sign in with the admin role.
        if ($user->role === 'admin' && strtolower((string) $user->email) !== $adminEmail) {
            return response()->json(['detail' => 'Forbidden'], 403);
        }

        return DB::transaction(function () use ($user) {
            $account = User::lockForUpdate()->find($user->id);
            if (!$account || $account->role !== $user->role || $account->password !== $user->password) {
                return response()->json(['detail' => 'Invalid credentials'], 401);
            }
            if ($account->is_deleted) {
                return response()->json([
                    'detail' => 'Account suspended or disabled',
                    'account_status' => 'suspended',
                ], 403);
            }

            if ($account->role === 'beneficiary' && $account->beneficiary?->blocksAccess()) {
                $registration = $account->beneficiary->registration();
                $registration['role'] = 'beneficiary';

                return response()->json([
                    'detail' => match ($registration['review_status']) {
                        Beneficiary::PENDING => 'Your beneficiary application is awaiting administrative approval.',
                        Beneficiary::REJECTED => 'Your beneficiary application was rejected. Correct and resubmit it.',
                        default => 'Complete your beneficiary registration before signing in.',
                    },
                    'registration' => $registration,
                ], 403, ['Cache-Control' => 'private, no-store']);
            }

            if ($account->role === 'volunteer' && $account->volunteer?->blocksAccess()) {
                $registration = $account->volunteer->registration();

                return response()->json([
                    'detail' => match ($registration['review_status']) {
                        Volunteer::PENDING => 'Your volunteer application is awaiting administrative approval.',
                        Volunteer::REJECTED => 'Your volunteer application was rejected. Correct and resubmit it.',
                        default => 'Complete your volunteer registration before signing in.',
                    },
                    'registration' => $registration,
                ], 403, ['Cache-Control' => 'private, no-store']);
            }

            if ($account->role === 'restaurant') {
                $organization = $account->donorOrganization()->first();
                if (!$organization?->canDonate()) {
                    $registration = DonorOrganization::registration($organization);
                    $registration['role'] = 'restaurant';
                    $detail = match ($registration['review_status']) {
                        DonorOrganization::PENDING => 'Your registration is awaiting administrative approval.',
                        DonorOrganization::REJECTED => 'Your registration was rejected. Correct it and resubmit for review.',
                        DonorOrganization::APPROVED => 'Your donor account has been suspended.',
                        default => 'Complete your donor registration before signing in.',
                    };

                    return response()->json(
                        ['detail' => $detail, 'registration' => $registration],
                        403,
                        ['Cache-Control' => 'private, no-store']
                    );
                }
            }

            return $this->authenticated($account);
        });
    }

    private function authenticated(User $user)
    {
        $token = $user->createToken($user->isAdmin() ? 'admin-token' : 'api-token')->plainTextToken;

        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        abort_if($user->is_deleted, 403, 'Account disabled');

        return new UserResource($user);
    }

    public function requestPasswordResetOtp(Request $request)
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
        ]);

        $raw = trim($data['identifier']);
        $emailLookup = strtolower($raw);
        $phoneLookup = PhoneNumber::normalize($raw);

        $user = User::where('is_deleted', false)
            ->where(function ($q) use ($emailLookup, $phoneLookup) {
                $q->where('email', $emailLookup);
                if ($phoneLookup !== null) {
                    $q->orWhere('phone', $phoneLookup);
                }
            })
            ->first();

        $expiresAt = now()->addMinutes(10);
        $channel = str_contains($raw, '@') ? 'email' : 'phone';

        if ($user) {
            $target = $channel === 'email' && $user->email ? $user->email : $user->phone;
            $effectiveChannel = $channel === 'email' && $user->email ? 'email' : 'phone';
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            DB::transaction(function () use ($user, $effectiveChannel, $target, $code, $expiresAt) {
                $staleIds = PasswordResetOtp::where('user_id', $user->id)
                    ->whereNull('verified_at')
                    ->pluck('id');
                if ($staleIds->isNotEmpty()) {
                    PasswordResetOtp::whereIn('id', $staleIds)->delete();
                }

                PasswordResetOtp::create([
                    'user_id' => $user->id,
                    'channel' => $effectiveChannel,
                    'target' => $target,
                    'code_hash' => Hash::make($code),
                    'attempts' => 0,
                    'expires_at' => $expiresAt,
                ]);
            }, 3);

            app(NotificationDispatcher::class)->send(
                $user,
                new PasswordResetOtpNotification($effectiveChannel, $target, $code),
                eventType: 'password_reset_otp',
                subjectType: 'user',
                subjectId: $user->id,
            );
        }

        return response()->json([
            'ok' => true,
            'channel' => $channel,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    public function resetPasswordWithOtp(Request $request)
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'size:6', 'regex:/\A[0-9]{6}\z/'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $raw = trim($data['identifier']);
        $emailLookup = strtolower($raw);
        $phoneLookup = PhoneNumber::normalize($raw);

        $user = User::where('is_deleted', false)
            ->where(function ($q) use ($emailLookup, $phoneLookup) {
                $q->where('email', $emailLookup);
                if ($phoneLookup !== null) {
                    $q->orWhere('phone', $phoneLookup);
                }
            })
            ->first();

        if (!$user) {
            return response()->json([
                'message' => 'The verification code is invalid or has expired.',
                'errors' => ['code' => ['The verification code is invalid or has expired.']],
            ], 422);
        }

        $error = null;
        DB::transaction(function () use ($user, $data, &$error) {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($account->is_deleted, 403, 'Account disabled');

            $otp = PasswordResetOtp::where('user_id', $account->id)
                ->whereNull('verified_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$otp || $otp->expires_at->isPast()) {
                $error = ['code' => ['The verification code is invalid or has expired.']];
                return;
            }
            if ($otp->attempts >= 5) {
                $error = ['code' => ['Too many invalid attempts. Request a new code.']];
                return;
            }
            if (!Hash::check($data['code'], $otp->code_hash)) {
                $otp->increment('attempts');
                $error = ['code' => ['The verification code is incorrect.']];
                return;
            }

            $otp->update(['verified_at' => now()]);
            $account->password = Hash::make($data['password']);
            $account->save();
            $account->tokens()->delete();
        }, 3);

        if ($error !== null) {
            $firstMessage = collect($error)->flatten()->first() ?? 'Password reset failed.';
            return response()->json([
                'message' => $firstMessage,
                'errors' => $error,
            ], 422);
        }

        return response()->json(['ok' => true]);
    }
}
