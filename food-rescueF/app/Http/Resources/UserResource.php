<?php

namespace App\Http\Resources;

use App\Services\TermsService;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        $termsService = app(TermsService::class);

        return [
            'id' => $this->id,
            'name' => $this->full_name,
            'email' => $this->email,
            'role' => $this->role,
            'phone' => $this->phone,
            'is_deleted' => (bool) $this->is_deleted,
            'terms_accepted_at' => optional($this->terms_accepted_at)->toIso8601String(),
            'terms_version' => $this->terms_version,
            'current_terms_version' => $termsService->currentVersion(),
            'has_outdated_terms' => $termsService->userHasOutdatedTerms($this->resource),
            'needs_terms_acceptance' => $termsService->userNeedsReacceptance($this->resource),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
