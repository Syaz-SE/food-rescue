<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Beneficiary;
use App\Models\DonorOrganization;
use App\Models\User;
use App\Models\Volunteer;
use App\Notifications\AccountStatusNotification;
use App\Services\BeneficiaryLimits;
use App\Services\DonorOrganizationService;
use App\Services\NotificationDispatcher;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminUserController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', Rule::in(['restaurant', 'donor', 'beneficiary', 'individual_beneficiary', 'institutional_beneficiary', 'volunteer', 'admin'])],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'pending', 'rejected', 'suspended', 'incomplete'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $users = User::withTrashed();
        $counts = (clone $users)->selectRaw('role, COUNT(*) as total')->groupBy('role')->pluck('total', 'role');
        $active = (clone $users)->where($this->activeAccounts(...))->count();
        $statistics = [
            'total' => $counts->sum(),
            'donors' => (int) ($counts['restaurant'] ?? 0),
            'beneficiaries' => (int) ($counts['beneficiary'] ?? 0),
            'volunteers' => (int) ($counts['volunteer'] ?? 0),
            'active' => $active,
            'inactive' => $counts->sum() - $active,
        ];

        if (!empty($filters['role'])) {
            match ($filters['role']) {
                'donor' => $users->where('role', 'restaurant'),
                'individual_beneficiary' => $users->where('role', 'beneficiary')
                    ->where(fn (Builder $q) => $q->whereHas('beneficiary', fn (Builder $b) => $b->where('beneficiary_type', Beneficiary::INDIVIDUAL))
                        ->orWhereDoesntHave('beneficiary')),
                'institutional_beneficiary' => $users->where('role', 'beneficiary')
                    ->whereHas('beneficiary', fn (Builder $b) => $b->whereIn('beneficiary_type', Beneficiary::INSTITUTIONS)),
                default => $users->where('role', $filters['role']),
            };
        }
        if (($search = $filters['search'] ?? '') !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $users->where(fn (Builder $query) => $query
                ->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$term]));
        }
        if (isset($filters['status'])) {
            match ($filters['status']) {
                'active' => $users->where($this->activeAccounts(...)),
                'inactive' => $users->whereNot($this->activeAccounts(...)),
                'suspended' => $users->where(fn (Builder $q) => $q
                    ->whereNotNull('users.deleted_at')
                    ->orWhere('is_deleted', true)
                    ->orWhere(fn (Builder $d) => $d->where('role', 'restaurant')
                        ->whereHas('donorOrganization', fn (Builder $o) => $o->where('review_status', DonorOrganization::APPROVED)->where('is_active', false)))),
                'pending' => $users->whereNull('users.deleted_at')->where('is_deleted', false)
                    ->where(fn (Builder $q) => $q
                        ->where(fn (Builder $d) => $d->where('role', 'restaurant')->whereHas('donorOrganization', fn (Builder $o) => $o->where('review_status', DonorOrganization::PENDING)))
                        ->orWhere(fn (Builder $b) => $b->where('role', 'beneficiary')->whereHas('beneficiary', fn (Builder $o) => $o->where('review_status', Beneficiary::PENDING)))
                        ->orWhere(fn (Builder $v) => $v->where('role', 'volunteer')->whereHas('volunteer', fn (Builder $o) => $o->where('review_status', Volunteer::PENDING)))),
                'rejected' => $users->whereNull('users.deleted_at')->where('is_deleted', false)
                    ->where(fn (Builder $q) => $q
                        ->where(fn (Builder $d) => $d->where('role', 'restaurant')->whereHas('donorOrganization', fn (Builder $o) => $o->where('review_status', DonorOrganization::REJECTED)))
                        ->orWhere(fn (Builder $b) => $b->where('role', 'beneficiary')->whereHas('beneficiary', fn (Builder $o) => $o->where('review_status', Beneficiary::REJECTED)))
                        ->orWhere(fn (Builder $v) => $v->where('role', 'volunteer')->whereHas('volunteer', fn (Builder $o) => $o->where('review_status', Volunteer::REJECTED)))),
                'incomplete' => $users->whereNull('users.deleted_at')->where('is_deleted', false)
                    ->where(fn (Builder $q) => $q
                        ->where(fn (Builder $d) => $d->where('role', 'restaurant')->whereDoesntHave('donorOrganization'))
                        ->orWhere(fn (Builder $b) => $b->where('role', 'beneficiary')->whereHas('beneficiary', fn (Builder $o) => $o->where('review_status', Beneficiary::INCOMPLETE)
                            ->orWhere(fn (Builder $leg) => $leg->whereNull('review_status')->whereIn('beneficiary_type', Beneficiary::INSTITUTIONS))))
                        ->orWhere(fn (Builder $v) => $v->where('role', 'volunteer')->whereHas('volunteer', fn (Builder $o) => $o->where('review_status', Volunteer::INCOMPLETE)))),
            };
        }

        $page = $users->with([
            'donorOrganization:user_id,review_status,is_active,workflow_version',
            'beneficiary:user_id,review_status,beneficiary_type,workflow_version',
            'volunteer:user_id,review_status,workflow_version,availability_status',
        ])
            ->latest()->orderByDesc('id')->paginate(25)->through($this->summary(...));

        return $this->privateJson($page->toArray() + ['statistics' => $statistics]);
    }

    public function show(int $id, DonorOrganizationService $organizations)
    {
        return $this->details(User::withTrashed()->findOrFail($id), $organizations);
    }

    public function update(Request $request, int $id, DonorOrganizationService $organizations)
    {
        try {
            $user = DB::transaction(function () use ($request, $id, $organizations) {
                $user = User::lockForUpdate()->findOrFail($id);
                if (is_string($request->input('phone_number'))) {
                    $normalized = PhoneNumber::normalize($request->input('phone_number'));
                    if ($normalized !== null) {
                        $request->merge(['phone_number' => $normalized]);
                    }
                }
                $rules = [
                    'full_name' => ['sometimes', 'required', 'string', 'max:255'],
                    'phone_number' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('users', 'phone')->ignore($user)],
                ];
                if (!$user->isAdmin()) {
                    if (is_string($request->input('email'))) {
                        $trimmedEmail = trim($request->input('email'));
                        $request->merge(['email' => $trimmedEmail === '' ? null : mb_strtolower($trimmedEmail)]);
                    }
                    $rules['email'] = ['sometimes', 'nullable', 'email', 'max:255',
                        Rule::unique('users', 'email')->ignore($user),
                        Rule::notIn([strtolower(env('ADMIN_EMAIL', 'admin@gmail.com'))]),
                    ];
                }

                $profileRules = $this->profileRules($user, editing: true);
                if ($profileRules) {
                    $rules['profile'] = ['sometimes', 'array:'.implode(',', array_keys($profileRules))];
                }
                $data = $this->validated($request, $rules + Arr::prependKeysWith($profileRules, 'profile.'));
                if (array_key_exists('phone_number', $data)) {
                    $user->phone = $data['phone_number'];
                }
                $user->fill(Arr::only($data, ['full_name', 'email']))->save();
                if (!empty($data['profile'])) {
                    $this->updateProfile($user, $data['profile'], $organizations, $request->user()->id);
                }

                return $user->fresh();
            });
        } catch (UniqueConstraintViolationException $exception) {
            $field = str_contains(strtolower($exception->getMessage()), 'phone') ? 'phone_number' : 'email';
            throw ValidationException::withMessages([$field => __('validation.unique', ['attribute' => $field])]);
        }

        return $this->details($user, $organizations);
    }

    public function activation(Request $request, int $id)
    {
        $data = $this->validated($request, [
            'active' => ['required', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        $active = (bool) $data['active'];
        $reason = $data['reason'] ?? null;

        [$user, $changed] = DB::transaction(function () use ($id, $active, $reason) {
            $user = User::lockForUpdate()->findOrFail($id);
            abort_if($user->isAdmin(), 403, 'Administrator account status is protected.');
            abort_if($user->role === 'restaurant', 409, 'Use the donor approval and activation workflow.');
            abort_if($user->role === 'beneficiary' && $user->beneficiary?->blocksAccess(),
                409, 'Account status changes require a completed registration and any required approval.');
            abort_if($user->role === 'volunteer' && $user->volunteer?->blocksAccess(),
                409, 'Account status changes require volunteer registration approval.');
            $changed = false;
            if ($user->is_deleted === $active) {
                $user->update(['is_deleted' => !$active]);
                $user->tokens()->delete();
                $changed = true;
            }

            return [$user->fresh(), $changed];
        });

        if ($changed) {
            app(NotificationDispatcher::class)->send(
                $user,
                new AccountStatusNotification($active, $reason),
                allowInactive: true,
            );
        }

        return $this->privateJson($this->summary($user));
    }

    private function activeAccounts(Builder $query): void
    {
        $query->whereNull('users.deleted_at')->where('is_deleted', false)
            ->where(fn (Builder $role) => $role->where('role', '!=', 'beneficiary')
                ->orWhereDoesntHave('beneficiary', fn (Builder $beneficiary) => $beneficiary->blocksAccess()))
            ->where(fn (Builder $role) => $role->where('role', '!=', 'volunteer')
                ->orWhereDoesntHave('volunteer', fn (Builder $volunteer) => $volunteer->blocksAccess()))
            ->where(fn (Builder $role) => $role->where('role', '!=', 'restaurant')->orWhereHas(
                'donorOrganization',
                fn (Builder $donor) => $donor->where('review_status', DonorOrganization::APPROVED)->where('is_active', true)
            ));
    }

    private function summary(User $user): array
    {
        $donor = $user->role === 'restaurant';
        $organization = $donor ? $user->donorOrganization : null;
        $beneficiary = $user->role === 'beneficiary' ? $user->beneficiary : null;
        $volunteer = $user->role === 'volunteer' ? $user->volunteer : null;
        $beneficiaryBlocked = $beneficiary?->blocksAccess() ?? false;
        $volunteerBlocked = $volunteer?->blocksAccess() ?? false;
        $blocked = $user->trashed() || $user->is_deleted || $beneficiaryBlocked || $volunteerBlocked;
        $active = !$blocked && (!$donor || $organization?->canDonate());

        $detailedStatus = match (true) {
            $user->trashed() || $user->is_deleted => 'suspended',
            $donor && $organization?->review_status === DonorOrganization::APPROVED && !$organization->is_active => 'suspended',
            $donor => $organization?->review_status === DonorOrganization::APPROVED ? 'active' : ($organization?->review_status ?? DonorOrganization::INCOMPLETE),
            $beneficiaryBlocked => $beneficiary?->review_status ?? Beneficiary::INCOMPLETE,
            $volunteerBlocked => $volunteer?->review_status ?? Volunteer::INCOMPLETE,
            default => 'active',
        };

        $registration = match (true) {
            $donor => [
                'review_status' => $organization?->review_status ?? DonorOrganization::INCOMPLETE,
                'version' => $organization?->workflow_version ?? 0,
            ],
            $beneficiary !== null => [
                'review_status' => $beneficiary->review_status ?? Beneficiary::LEGACY,
                'beneficiary_type' => $beneficiary->beneficiary_type,
                'version' => $beneficiary->workflow_version ?? 0,
            ],
            $volunteer !== null => [
                'review_status' => $volunteer->review_status ?? Volunteer::LEGACY,
                'version' => $volunteer->workflow_version ?? 0,
            ],
            default => null,
        };

        return [
            'id' => $user->id,
            'full_name' => $user->full_name,
            'email' => $user->email,
            'phone_number' => $user->phone,
            'user_type' => $user->role,
            'beneficiary_type' => $beneficiary?->beneficiary_type,
            'account_status' => $active ? 'active' : 'inactive',
            'detailed_status' => $detailedStatus,
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
            'can_edit' => !$user->trashed(),
            'can_change_status' => !$user->trashed() && !$user->isAdmin() && !$beneficiaryBlocked && !$volunteerBlocked
                && (!$donor || (!$blocked && $organization?->is_verified)),
            'registration' => $registration,
        ];
    }

    private function details(User $user, DonorOrganizationService $organizations)
    {
        $profile = match ($user->role) {
            'restaurant' => $organizations->details($user->donorOrganization),
            'beneficiary' => $user->beneficiary?->only(array_keys($this->profileRules($user))),
            'volunteer' => $user->volunteer?->only([...array_keys($this->profileRules($user)), 'rating_avg']),
            default => null,
        };

        $acceptance = $user->termsAcceptances()->latest('accepted_at')->latest('id')->first();

        return $this->privateJson($this->summary($user) + [
            'profile' => $profile,
            'profile_editable' => array_keys($this->profileRules($user, editing: true)),
            'policy_acceptance' => $acceptance?->policyDetails(),
        ]);
    }

    private function profileRules(User $user, bool $editing = false): array
    {
        $rules = match ($user->role) {
            'restaurant' => $user->donorOrganization ? [
                'phone_number' => ['sometimes', 'required', 'string', 'regex:/\A\+?[0-9]{7,15}\z/'],
                'email' => ['nullable', 'email', 'max:255'],
                'pickup_notes' => ['nullable', 'string', 'max:1000'],
            ] : [],
            'beneficiary' => [
                'org_name' => ['nullable', 'string', 'max:255'],
                'beneficiary_type' => ['nullable', Rule::in(Beneficiary::TYPES)],
                'family_members_count' => ['nullable', 'integer', 'between:1,65535'],
                'priority_level' => ['nullable', Rule::in(['low', 'normal', 'medium', 'high'])],
                'daily_limit' => ['nullable', 'integer', 'between:0,2147483647'],
                'license_number' => ['nullable', 'string', 'max:64'],
                'contact_person' => ['nullable', 'string', 'max:255'],
                'phone_number' => ['nullable', 'string', 'max:50'],
                'address' => ['nullable', 'string', 'max:500'],
                'is_verified' => ['nullable', 'boolean'],
            ],
            'volunteer' => [
                'vehicle_type' => ['nullable', 'string', 'max:64'],
                'vehicle_capacity' => ['nullable', 'integer', 'min:1', 'max:10000'],
                'has_refrigeration' => ['nullable', 'boolean'],
                'license_number' => ['nullable', 'string', 'max:64'],
                'phone_number' => ['nullable', 'string', 'max:50'],
                'availability_status' => ['nullable', Rule::in(['available', 'unavailable'])],
            ],
            default => [],
        };
        if ($editing && $user->role === 'beneficiary') {
            $profile = $user->beneficiary;
            if ($profile?->review_status !== null || in_array($profile?->beneficiary_type, Beneficiary::INSTITUTIONS, true)) {
                return Arr::only($rules, ['daily_limit', 'priority_level']);
            }
            unset($rules['is_verified']);
        }

        return $rules;
    }

    private function updateProfile(User $user, array $data, DonorOrganizationService $organizations, int $actorId): void
    {
        if ($user->role === 'restaurant') {
            $organization = $user->donorOrganization;
            $organization->fill($data);
            if ($organization->isDirty()) {
                $organizations->archive($organization);
                ++$organization->workflow_version;
                $organization->save();
                $user->touch();
            }
            return;
        }

        $profile = $user->role === 'beneficiary' ? $user->beneficiary()->firstOrNew() : $user->volunteer()->firstOrNew();
        if ($profile->exists || array_filter($data, fn ($value) => $value !== null)) {
            $previousLimit = $profile instanceof Beneficiary ? $profile->daily_limit : null;
            $profile->fill($data);
            if ($profile->isDirty()) {
                $profile->save();
                if ($profile instanceof Beneficiary) {
                    app(BeneficiaryLimits::class)->audit($profile->beneficiary_type ?? Beneficiary::INDIVIDUAL,
                        $profile->getKey(), $previousLimit, $profile->daily_limit, $actorId);
                }
                $user->touch();
            }
        }
    }

    private function validated(Request $request, array $rules): array
    {
        if (array_diff(array_keys($request->all()), array_keys($rules))) {
            throw ValidationException::withMessages(['user' => 'The request contains fields that cannot be updated.']);
        }

        return $request->validate($rules);
    }

    private function privateJson(array $data)
    {
        return response()->json($data, headers: ['Cache-Control' => 'private, no-store']);
    }
}
