<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Beneficiary;
use App\Models\User;
use App\Services\BeneficiaryRegistrationService;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BeneficiaryRegistrationController extends Controller
{
    public function access(Request $request, BeneficiaryRegistrationService $service)
    {
        $credentials = $request->validate([
            'identifier' => ['required_without:email', 'nullable', 'string'],
            'email' => ['required_without:identifier', 'nullable', 'string'],
            'password' => ['required', 'string'],
        ]);
        $identifier = $credentials['identifier'] ?? $credentials['email'];
        $user = $this->applicant($request, $identifier, $credentials['password']);
        $profile = $user->beneficiary()->firstOrNew();
        $registration = $profile->registration();
        $details = $registration['can_submit'] ? $profile->only(BeneficiaryRegistrationService::PROFILE_FIELDS) : null;
        if ($details !== null) {
            $details['full_name'] ??= $user->full_name;
            $details['phone_number'] ??= $user->phone;
        }

        return response()->json([
            'registration' => $registration,
            'profile' => $details,
            'documents' => $details === null ? [] : $service->documents($profile),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function submit(Request $request, BeneficiaryRegistrationService $service)
    {
        abort_if($request->query->count(), 422, 'Use the request body for registration credentials.');
        $credentials = $request->validate([
            'identifier' => ['required_without:account_email', 'nullable', 'string'],
            'account_email' => ['required_without:identifier', 'nullable', 'string'],
            'password' => ['required', 'string'],
        ]);
        $identifier = $credentials['identifier'] ?? $credentials['account_email'];
        $user = $this->applicant($request, $identifier, $credentials['password']);
        $association = in_array($request->input('beneficiary_type'), Beneficiary::INSTITUTIONS, true);
        $identity = ['sometimes', 'bail', 'required', 'file', 'mimetypes:image/jpeg,image/png',
            'extensions:jpg,jpeg,png', 'dimensions:min_width=1,min_height=1', 'max:3072'];
        $orgDoc = ['sometimes', 'bail', 'required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png',
            'extensions:pdf,jpg,jpeg,png', 'max:5120'];

        $rules = [
            'beneficiary_type' => ['required', Rule::in(Beneficiary::TYPES)],
            'version' => ['required', 'integer', 'min:0'],
            'phone_number' => ['required', 'string', 'regex:' . PhoneNumber::REGEX],
            'national_id' => ['required', 'string', 'regex:/\A[0-9]{6,20}\z/'],
            'address' => ['required', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'decimal:0,6'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'decimal:0,6'],
            'identity_front' => $identity,
            'identity_back' => $identity,
        ] + ($association ? [
            'org_name' => ['required', 'string', 'max:255'],
            'license_number' => ['required', 'string', 'max:64', 'regex:/\A[\pL\pN][\pL\pN .\/-]*\z/u'],
            'contact_person' => ['required', 'string', 'max:255', 'regex:/\pL/u'],
            'email' => ['nullable', 'email', 'max:255'],
            'people_served' => ['nullable', 'integer', 'between:1,2147483647'],
            'registration_document' => $orgDoc,
            'official_letter' => ['sometimes', 'bail', 'nullable', 'file', 'mimetypes:application/pdf,image/jpeg,image/png',
                'extensions:pdf,jpg,jpeg,png', 'max:5120'],
        ] : [
            'full_name' => ['required', 'string', 'max:255', 'regex:/\pL/u'],
            'family_members_count' => ['required', 'integer', 'between:1,65535'],
        ]);

        if (array_diff(array_keys($request->all()), [...array_keys($rules), 'identifier', 'account_email', 'password'])) {
            throw ValidationException::withMessages(['profile' => 'The application contains unsupported fields.']);
        }

        $this->normalizeNumbers($request);
        $profile = $service->submit($user, $request->validate($rules));

        return response()->json(['registration' => $profile->registration()], 201, ['Cache-Control' => 'private, no-store']);
    }

    private function applicant(Request $request, string $identifier, string $password): User
    {
        abort_if($request->query->count(), 422, 'Use the request body for registration credentials.');
        $trimmed = trim($identifier);
        $lower = strtolower($trimmed);
        $phone = PhoneNumber::normalize($trimmed);

        $user = User::where('role', 'beneficiary')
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

    private function normalizeNumbers(Request $request): void
    {
        $digits = array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789'));
        foreach (['national_id', 'phone_number'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $value = strtr($value, $digits);
                $request->merge([$field => $field === 'phone_number' ? str_replace([' ', '-', '(', ')'], '', $value) : $value]);
            }
        }
    }
}
