<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\VolunteerRegistrationService;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class VolunteerRegistrationController extends Controller
{
    public function access(Request $request, VolunteerRegistrationService $service)
    {
        abort_if($request->query->count(), 422, 'Use the request body for registration credentials.');
        $credentials = $request->validate([
            'identifier' => ['required_without:email', 'nullable', 'string'],
            'email' => ['required_without:identifier', 'nullable', 'string'],
            'password' => ['required', 'string'],
        ]);
        $identifier = $credentials['identifier'] ?? $credentials['email'];
        $user = $this->applicant($identifier, $credentials['password']);
        $profile = $user->volunteer()->firstOrNew();
        $registration = $profile->registration();
        $details = $registration['can_submit'] ? $profile->only(VolunteerRegistrationService::PROFILE_FIELDS) : null;
        if ($details !== null) {
            $details['full_name'] ??= $user->full_name;
            $details['phone_number'] ??= $user->phone;
            $details['address'] ??= $user->address;
        }

        return response()->json([
            'registration' => $registration,
            'profile' => $details,
            'documents' => $details === null ? [] : $service->documents($profile),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function submit(Request $request, VolunteerRegistrationService $service)
    {
        abort_if($request->query->count(), 422, 'Use the request body for registration credentials.');
        $credentials = $request->validate([
            'identifier' => ['required_without:account_email', 'nullable', 'string'],
            'account_email' => ['required_without:identifier', 'nullable', 'string'],
            'password' => ['required', 'string'],
        ]);
        $identifier = $credentials['identifier'] ?? $credentials['account_email'];
        $user = $this->applicant($identifier, $credentials['password']);

        $identity = [
            'sometimes', 'bail', 'required', 'file',
            'mimetypes:image/jpeg,image/png', 'extensions:jpg,jpeg,png',
            'dimensions:min_width=1,min_height=1', 'max:3072',
        ];
        $licenseDoc = [
            'sometimes', 'bail', 'nullable', 'file',
            'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png',
            'max:5120',
        ];

        $rules = [
            'version' => ['required', 'integer', 'min:0'],
            'full_name' => ['required', 'string', 'max:255', 'regex:/\pL/u'],
            'national_id' => ['required', 'string', 'regex:/\A[0-9]{6,20}\z/'],
            'phone_number' => ['required', 'string', 'regex:' . PhoneNumber::REGEX],
            'address' => ['required', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'decimal:0,6'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'decimal:0,6'],
            'vehicle_type' => ['nullable', 'string', 'max:64'],
            'vehicle_capacity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'has_refrigeration' => ['nullable', 'boolean'],
            'license_number' => ['nullable', 'string', 'max:64'],
            'identity_front' => $identity,
            'identity_back' => $identity,
            'driving_license' => $licenseDoc,
        ];

        $allowed = [...array_keys($rules), 'identifier', 'account_email', 'password'];
        if (array_diff(array_keys($request->all()), $allowed)) {
            throw ValidationException::withMessages(['profile' => 'The application contains unsupported fields.']);
        }

        foreach (['national_id', 'phone_number'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => PhoneNumber::normalize($request->input($field))]);
            }
        }

        $profile = $service->submit($user, $request->validate($rules));

        return response()->json(['registration' => $profile->registration()], 201, ['Cache-Control' => 'private, no-store']);
    }

    private function applicant(string $identifier, string $password): User
    {
        $trimmed = trim($identifier);
        $lower = strtolower($trimmed);
        $phone = PhoneNumber::normalize($trimmed);

        $user = User::where('role', 'volunteer')
            ->where(function ($q) use ($lower, $phone) {
                $q->where('email', $lower);
                if ($phone !== null) {
                    $q->orWhere('phone', $phone);
                }
            })
            ->first();

        abort_unless($user && Hash::check($password, $user->password), 401, 'Invalid credentials.');
        abort_if($user->is_deleted, 403, 'Account disabled.');

        return $user;
    }
}
