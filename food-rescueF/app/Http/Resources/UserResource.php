<?php

namespace App\Http\Resources;

use App\Models\Beneficiary;
use App\Models\DonorOrganization;
use App\Models\Volunteer;
use App\Services\BeneficiaryLimits;
use App\Services\TermsService;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        $termsService = app(TermsService::class);
        $user = $this->resource;

        [$verificationStatus, $accountStatus, $profile] = $this->resolveProfileState();

        return [
            'id' => $user->id,
            'name' => $user->full_name,
            'email' => $user->email,
            'role' => $user->role,
            'phone' => $user->phone,
            'address' => $user->address ?? $profile['address'] ?? null,
            'is_deleted' => (bool) $user->is_deleted,
            'verification_status' => $verificationStatus,
            'account_status' => $accountStatus,
            'profile' => $profile,
            'daily_benefit_summary' => $this->when(
                $user->role === 'beneficiary',
                fn () => app(BeneficiaryLimits::class)->summary($user->id, $user->beneficiary)
            ),
            'terms_accepted_at' => optional($user->terms_accepted_at)->toIso8601String(),
            'terms_version' => $user->terms_version,
            'current_terms_version' => $termsService->currentVersion(),
            'has_outdated_terms' => $termsService->userHasOutdatedTerms($user),
            'needs_terms_acceptance' => $termsService->userNeedsReacceptance($user),
            'created_at' => optional($user->created_at)->toIso8601String(),
        ];
    }

    private function resolveProfileState(): array
    {
        $user = $this->resource;

        if ($user->is_deleted || $user->trashed()) {
            return ['suspended', 'suspended', null];
        }

        if ($user->role === 'admin') {
            return ['approved', 'active', null];
        }

        if ($user->role === 'restaurant') {
            $org = $user->donorOrganization;
            $status = $org?->review_status ?? DonorOrganization::INCOMPLETE;
            $account = $org?->canDonate() ? 'active' : ($status === DonorOrganization::APPROVED ? 'suspended' : $status);
            $profile = $org ? [
                'org_name' => $org->org_name,
                'donor_type' => $org->donor_type,
                'commercial_lic' => $org->commercial_lic,
                'address' => $org->address,
                'contact_person' => $org->contact_person,
                'pickup_notes' => $org->pickup_notes,
                'review_status' => $status,
                'is_active' => (bool) $org->is_active,
                'status_reason' => $org->status_reason,
            ] : null;

            return [$status, $account, $profile];
        }

        if ($user->role === 'beneficiary') {
            $ben = $user->beneficiary;
            $status = $ben ? $ben->reviewStatus() : Beneficiary::LEGACY;
            $account = ($ben && $ben->blocksAccess()) ? $status : 'active';
            $profile = $ben ? [
                'beneficiary_type' => $ben->beneficiary_type,
                'org_name' => $ben->org_name,
                'license_number' => $ben->license_number,
                'family_members_count' => $ben->family_members_count,
                'people_served' => $ben->people_served,
                'priority_level' => $ben->priority_level ?? 'normal',
                'daily_limit' => $ben->daily_limit,
                'address' => $ben->address ?? $user->address,
                'latitude' => $ben->latitude !== null ? (float) $ben->latitude : null,
                'longitude' => $ben->longitude !== null ? (float) $ben->longitude : null,
                'review_status' => $status,
                'is_verified' => (bool) $ben->is_verified,
                'status_reason' => $ben->status_reason,
            ] : null;

            return [$status === Beneficiary::LEGACY ? 'approved' : $status, $account, $profile];
        }

        if ($user->role === 'volunteer') {
            $vol = $user->volunteer;
            $status = $vol ? $vol->reviewStatus() : Volunteer::LEGACY;
            $account = ($vol && $vol->blocksAccess()) ? $status : 'active';
            $profile = $vol ? [
                'vehicle_type' => $vol->vehicle_type,
                'vehicle_capacity' => $vol->vehicle_capacity,
                'has_refrigeration' => (bool) $vol->has_refrigeration,
                'license_number' => $vol->license_number,
                'availability_status' => $vol->availability_status ?? 'available',
                'address' => $vol->address ?? $user->address,
                'rating_avg' => $vol->rating_avg,
                'review_status' => $status,
                'status_reason' => $vol->status_reason,
            ] : null;

            return [$status === Volunteer::LEGACY ? 'approved' : $status, $account, $profile];
        }

        return ['approved', 'active', null];
    }
}
