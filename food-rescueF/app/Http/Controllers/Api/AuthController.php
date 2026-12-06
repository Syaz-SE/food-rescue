<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\DonorOrganization;
use App\Models\User;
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
            'terms_accepted' => ['required', 'accepted'],
        ]);

        $user = DB::transaction(function () use ($data, $termsService) {
            $user = User::create([
                'full_name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'phone' => $data['phone'] ?? null,
                'role' => $data['role'],
                'is_deleted' => false,
            ]);

            $termsService->recordAcceptance($user);

            return $user->fresh();
        });

        if ($user->role === 'restaurant') {
            return response()->json(['registration' => DonorOrganization::registration(null)], 201);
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

        if ($user->role === 'restaurant') {
            return DB::transaction(function () use ($user, $email) {
                $donor = User::whereKey($user->id)->lockForUpdate()->first();
                if (!$donor || $donor->is_deleted || $donor->role !== 'restaurant' || strtolower($donor->email) !== $email
                    || $donor->password !== $user->password) {
                    return response()->json(['detail' => 'Invalid email or password'], 401);
                }
                $organization = $donor->donorOrganization()->first();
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

                return $this->authenticated($donor);
            });
        }

        return $this->authenticated($user);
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
}
