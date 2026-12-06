<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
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
