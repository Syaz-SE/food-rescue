<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Beneficiary;
use App\Models\DonorOrganization;
use App\Models\PasswordResetOtp;
use App\Models\User;
<<<<<<< Updated upstream
=======
use App\Models\Volunteer;
use App\Notifications\PasswordResetOtpNotification;
>>>>>>> Stashed changes
use App\Services\TermsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    /**
     * Public registration. Admin role is NEVER allowed here.
     */
    public function register(Request $request, TermsService $termsService)
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower($request->input('email'))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::notIn([strtolower(env('ADMIN_EMAIL', 'admin@gmail.com'))]), 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'phone' => ['nullable', 'string', 'max:50'],
            'role' => ['required', Rule::in(['restaurant', 'beneficiary', 'volunteer'])],
        ] + TermsService::acceptanceRules());

        $user = DB::transaction(function () use ($data, $termsService) {
            $user = User::create([
                'full_name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'phone' => $data['phone'] ?? null,
                'role' => $data['role'],
                'is_deleted' => false,
            ]);

            $termsService->recordAcceptance($user, $data['policy_version']);
            if ($user->role === 'beneficiary') {
                $user->beneficiary()->forceCreate(['review_status' => Beneficiary::INCOMPLETE]);
            }

            return $user->fresh();
        });

        if ($user->role === 'restaurant') {
            return response()->json(['registration' => DonorOrganization::registration(null)], 201);
        }
        if ($user->role === 'beneficiary') {
            return response()->json(['registration' => $user->beneficiary->registration()], 201);
        }

        $token = $user->createToken('api-token')->plainTextToken;
        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
        ], 201);
    }

    /**
     * Login against the stored hash, with initial provisioning for the configured admin.
     */
    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($data['email']));
        $password = $data['password'];

        $user = User::withTrashed()->where('email', $email)->first();
        $adminEmail = strtolower(env('ADMIN_EMAIL', 'admin@gmail.com'));
        $adminPassword = env('ADMIN_PASSWORD', 'admin');
        if (!$user && $email === $adminEmail && $password === $adminPassword) {
            $user = User::withTrashed()->firstOrCreate(
                ['email' => $adminEmail],
                [
                    'full_name' => 'Platform Admin',
                    'password' => Hash::make($adminPassword),
                    'role' => 'admin',
                    'is_deleted' => false,
                ]
            );
        }

        if (!$user || $user->trashed() || !Hash::check($password, $user->password)) {
            return response()->json(['detail' => 'Invalid email or password'], 401);
        }
        if ($user->is_deleted) {
            return response()->json(['detail' => 'Account disabled'], 403);
        }
        // Only the configured admin identity can sign in with the admin role.
        if ($user->role === 'admin' && $email !== $adminEmail) {
            return response()->json(['detail' => 'Forbidden'], 403);
        }

        return DB::transaction(function () use ($user, $email) {
            $account = User::lockForUpdate()->find($user->id);
            if (!$account || $account->role !== $user->role || strtolower($account->email) !== $email
                || $account->password !== $user->password) {
                return response()->json(['detail' => 'Invalid email or password'], 401);
            }
            if ($account->is_deleted) {
                return response()->json(['detail' => 'Account disabled'], 403);
            }
            if ($account->role === 'beneficiary' && $account->beneficiary?->blocksAccess()) {
                $registration = $account->beneficiary->registration();
                $registration['role'] = 'beneficiary';

                return response()->json([
                    'detail' => match ($registration['review_status']) {
                        Beneficiary::PENDING => 'Your beneficiary application is awaiting approval.',
                        Beneficiary::REJECTED => 'Correct and resubmit your beneficiary application.',
                        default => 'Complete your beneficiary registration before signing in.',
                    },
                    'registration' => $registration,
                ], 403, ['Cache-Control' => 'private, no-store']);
            }
            if ($account->role === 'restaurant') {
                $organization = $account->donorOrganization()->first();
                if (!$organization?->canDonate()) {
                    $registration = DonorOrganization::registration($organization);
                    $detail = match ($registration['review_status']) {
                        DonorOrganization::PENDING => 'Your registration is awaiting administrative approval.',
                        DonorOrganization::REJECTED => 'Your registration was rejected. Correct it and resubmit for review.',
                        DonorOrganization::APPROVED => 'Your donor account has been deactivated.',
                        default => 'Complete your donor registration before signing in.',
                    };
                    return response()->json(['detail' => $detail, 'registration' => $registration], 403,
                        ['Cache-Control' => 'private, no-store']);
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

    /**
     * Requirement 3.5: Request a 6-digit password recovery OTP sent to registered phone (or email if present).
     */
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

            $user->notify(new PasswordResetOtpNotification($effectiveChannel, $target, $code));
        }

        // Generic response avoids account enumeration while confirming OTP dispatch details.
        return response()->json([
            'ok' => true,
            'channel' => $channel,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    /**
     * Requirement 3.5: Verify password recovery OTP and reset the password.
     */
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
