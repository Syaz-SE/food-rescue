<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DonorOrganization;
use App\Models\User;
use App\Services\DonorOrganizationService;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DonorOrganizationController extends Controller
{
    public function status(Request $request)
    {
        return response()->json(
            DonorOrganization::registration($request->user()->donorOrganization()->first()),
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    public function show(Request $request, DonorOrganizationService $organizations)
    {
        return $this->organizationResponse($request->user()->donorOrganization()->first(), $organizations);
    }

    public function store(Request $request, DonorOrganizationService $organizations)
    {
        return $this->save($request, $request->user(), $organizations, false);
    }

    public function applicantDetails(Request $request, DonorOrganizationService $organizations)
    {
        $organization = $this->applicant($request)->donorOrganization()->first();
        abort_if($organization?->review_status === DonorOrganization::APPROVED, 403);
        if ($organization && !$organization->canSubmit()) {
            return response()->json(['registration' => DonorOrganization::registration($organization)], headers: ['Cache-Control' => 'private, no-store']);
        }

        return $this->organizationResponse($organization, $organizations);
    }

    public function submitApplication(Request $request, DonorOrganizationService $organizations)
    {
        $emailField = $request->has('identifier')
            ? 'identifier'
            : ($request->has('account_email') ? 'account_email' : 'email');
        $owner = $this->applicant($request, $emailField);
        return $this->save($request, $owner, $organizations, true);
    }

    private function applicant(Request $request, string $emailField = 'email'): User
    {
        abort_if($request->query->count(), 422, 'Send registration credentials in the request body.');
        $field = $request->has('identifier') ? 'identifier' : $emailField;
        $credentials = $request->validate([$field => ['required', 'string'], 'password' => ['required', 'string']]);
        $raw = trim($credentials[$field]);
        $lower = strtolower($raw);
        $phone = PhoneNumber::normalize($raw);

        $donor = User::where('role', 'restaurant')
            ->where(function ($q) use ($lower, $phone) {
                $q->where('email', $lower);
                if ($phone !== null) {
                    $q->orWhere('phone', $phone);
                }
            })
            ->first();
        abort_unless($donor && !$donor->is_deleted && Hash::check($credentials['password'], $donor->password), 401, 'Invalid registration credentials.');

        return $donor;
    }

    private function save(Request $request, User $owner, DonorOrganizationService $organizations, bool $applicant)
    {
        $fields = $request->all();
        if ($applicant && ($request->has('account_email') || $request->has('identifier'))) {
            foreach (DonorOrganization::LEGACY_FIELDS as $legacy => $field) {
                if (array_key_exists($field, $fields)) {
                    if (array_key_exists($legacy, $fields)) {
                        throw ValidationException::withMessages([$legacy => 'Send only one value for this field.']);
                    }
                    $fields[$legacy] = $fields[$field];
                    unset($fields[$field]);
                }
            }
        }

        $rules = [
            'organization_name' => ['required', 'string', 'max:255'],
            'business_activity' => ['required', 'string', Rule::in(['restaurant', 'bakery', 'food_store', 'other'])],
            'registration_number' => ['required', 'string', 'max:64', 'regex:/\A[\pL\pN][\pL\pN .\/-]*\z/u'],
            'organization_address' => ['required', 'string', 'max:500'],
            'pickup_notes' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['sometimes', 'required', 'numeric', 'between:-90,90', 'decimal:0,6'],
            'longitude' => ['sometimes', 'required', 'numeric', 'between:-180,180', 'decimal:0,6'],
            'location_confirmed' => ['sometimes', 'accepted'],
            'version' => ['sometimes', 'required', 'integer', 'min:0'],
            'responsible_name' => ['required', 'string', 'max:255', 'regex:/\pL/u'],
            'national_id' => ['required', 'string', 'regex:/\A[0-9]{6,20}\z/'],
            'responsible_phone' => ['required', 'string', 'regex:/\A\+?[0-9]{7,15}\z/'],
            'responsible_email' => ['nullable', 'email', 'max:255'],
            'registration_document' => ['sometimes', 'bail', 'required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:5120'],
            'identity_front' => ['sometimes', 'bail', 'required', 'file', 'mimetypes:image/jpeg,image/png', 'extensions:jpg,jpeg,png', 'dimensions:min_width=1,min_height=1', 'max:3072'],
            'identity_back' => ['sometimes', 'bail', 'required', 'file', 'mimetypes:image/jpeg,image/png', 'extensions:jpg,jpeg,png', 'dimensions:min_width=1,min_height=1', 'max:3072'],
        ];

        $allowed = $applicant ? array_merge(array_keys($rules), ['identifier', 'account_email', 'email', 'password']) : array_keys($rules);
        if (array_diff(array_keys($fields), $allowed)) {
            throw ValidationException::withMessages(['organization' => 'The request contains unsupported fields.']);
        }

        $data = Validator::make($this->normalizeNumbers($fields), $rules)->validate();
        foreach (DonorOrganization::LEGACY_FIELDS as $legacy => $field) {
            if (array_key_exists($legacy, $data)) {
                $data[$field] = $data[$legacy];
                unset($data[$legacy]);
            }
        }
        $organization = $organizations->save($owner, $data, $applicant);

        return $this->organizationResponse($organization, $organizations);
    }

    public function download(Request $request, string $document, DonorOrganizationService $organizations)
    {
        return $organizations->download($request->user()->donorOrganization()->first(), $document);
    }

    private function organizationResponse(?DonorOrganization $organization, DonorOrganizationService $organizations)
    {
        return response()->json([
            'organization' => $organizations->details($organization),
            'registration' => DonorOrganization::registration($organization),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function normalizeNumbers(array $fields): array
    {
        $digits = array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789'));
        foreach (['national_id', 'responsible_phone'] as $field) {
            $value = $fields[$field] ?? null;
            if (is_string($value)) {
                $value = strtr($value, $digits);
                if ($field === 'responsible_phone') {
                    $value = str_replace([' ', '-', '(', ')'], '', $value);
                }
                $fields[$field] = $value;
            }
        }
        return $fields;
    }
}
