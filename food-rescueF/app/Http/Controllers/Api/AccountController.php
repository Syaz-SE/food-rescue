<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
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
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];

        if (!$user->isAdmin()) {
            if (is_string($request->input('email'))) {
                $request->merge(['email' => strtolower($request->input('email'))]);
            }
            $rules['email'] = [
                'sometimes', 'bail', 'required', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($user),
            ];
            $adminEmail = strtolower(env('ADMIN_EMAIL', 'admin@gmail.com'));
            if ($adminEmail !== strtolower($user->email)) {
                $rules['email'][] = Rule::notIn([$adminEmail]);
            }
        }

        $this->validateFields($request, array_keys($rules));
        $data = $request->validate($rules);

        if (array_key_exists('name', $data)) {
            $user->full_name = $data['name'];
        }
        $user->fill(array_intersect_key($data, ['email' => true, 'phone' => true]));

        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }

        return new UserResource($user->refresh());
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
