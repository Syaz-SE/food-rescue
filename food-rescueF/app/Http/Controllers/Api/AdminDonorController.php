<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FoodResource;
use App\Models\DonorOrganization;
use App\Models\User;
use App\Notifications\DonorStatusNotification;
use App\Services\DonorOrganizationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminDonorController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'review_status' => ['nullable', Rule::in(['incomplete', 'pending', 'approved', 'rejected'])],
            'account_status' => ['nullable', Rule::in(['active', 'inactive'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $donors = User::query()->where('role', 'restaurant')->with('donorOrganization');
        $review = $filters['review_status'] ?? null;
        if ($review === DonorOrganization::INCOMPLETE) {
            $donors->whereDoesntHave('donorOrganization');
        } elseif ($review) {
            $donors->whereHas('donorOrganization', fn ($query) => $query->where('review_status', $review));
        }
        if (!empty($filters['account_status'])) {
            $active = fn ($query) => $query->where('review_status', DonorOrganization::APPROVED)->where('is_active', true);
            if ($filters['account_status'] === 'active') {
                $donors->whereHas('donorOrganization', $active)->where('is_deleted', false);
            } else {
                $donors->where(fn ($query) => $query->where('is_deleted', true)->orWhereDoesntHave('donorOrganization', $active));
            }
        }

        return $this->privateJson($donors->latest()->orderByDesc('id')->paginate(30)->through(fn (User $donor) => $this->summary($donor)));
    }

    public function show(int $id, DonorOrganizationService $organizations)
    {
        $donor = $this->donor($id);
        $foods = $donor->foods()->latest()->orderByDesc('id')->get();
        $foods->each(fn ($food) => $food->setRelation('restaurant', $donor));

        return $this->privateJson($this->summary($donor) + [
            'organization' => $organizations->details($donor->donorOrganization),
            'donation_count' => $foods->count(),
            'donations' => FoodResource::collection($foods)->resolve(),
        ]);
    }

    public function download(Request $request, int $id, string $document, DonorOrganizationService $organizations)
    {
        $data = $request->validate(['version' => ['sometimes', 'integer', 'min:1']]);
        $organization = $this->donor($id)->donorOrganization;
        if (isset($data['version'])) {
            abort_unless($organization?->workflow_version === (int) $data['version'], 409, 'The registration has changed.');
        }

        return $organizations->download($organization, $document);
    }

    public function review(Request $request, int $id, DonorOrganizationService $organizations)
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['required_if:decision,reject', 'nullable', 'string', 'max:1000'],
            'version' => ['required', 'integer', 'min:1'],
        ]);

        return $this->transition($id, (int) $data['version'], function (DonorOrganization $organization) use ($data, $request, $organizations) {
            abort_unless($organization->review_status === DonorOrganization::PENDING, 409, 'Only a pending registration can be reviewed.');
            $approved = $data['decision'] === 'approve';
            if ($approved) {
                $errors = [];
                if (blank($organization->address)) {
                    $errors['address'] = 'The donor must submit the organization address before approval.';
                }
                if (in_array(false, $organizations->documents($organization), true)) {
                    $errors['documents'] = 'All three documents must be available before approval.';
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
            }

            $organization->review_status = $approved ? DonorOrganization::APPROVED : DonorOrganization::REJECTED;
            $organization->is_active = $approved;
            $organization->status_reason = $approved ? null : $data['reason'];
            $organization->reviewed_by = $request->user()->id;
            $organization->reviewed_at = now();

            return $organization->review_status;
        });
    }

    public function activation(Request $request, int $id)
    {
        $data = $request->validate([
            'active' => ['required', 'boolean'],
            'reason' => [Rule::requiredIf(!$request->boolean('active')), 'nullable', 'string', 'max:1000'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $active = (bool) $data['active'];

        return $this->transition($id, (int) $data['version'], function (DonorOrganization $organization) use ($active, $data) {
            abort_unless($organization->review_status === DonorOrganization::APPROVED && $organization->is_active !== $active,
                409, 'This activation change is unavailable for the current status.');

            $organization->is_active = $active;
            $organization->status_reason = $active ? null : $data['reason'];

            return $active ? 'reactivated' : 'deactivated';
        });
    }

    private function transition(int $id, int $version, Closure $apply)
    {
        $registration = DB::transaction(function () use ($id, $version, $apply) {
            $donor = User::where('role', 'restaurant')->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($donor->is_deleted, 409, 'This donor account is disabled.');
            $organization = $donor->donorOrganization()->firstOrFail();
            abort_unless($organization->workflow_version === $version, 409, 'The registration has changed. Reload its details.');

            $event = $apply($organization);
            ++$organization->workflow_version;
            $organization->save();
            $donor->tokens()->delete();
            $donor->notify(new DonorStatusNotification($event));

            return DonorOrganization::registration($organization);
        });

        return $this->privateJson(['registration' => $registration]);
    }

    private function donor(int $id): User
    {
        return User::where('role', 'restaurant')->with('donorOrganization')->findOrFail($id);
    }

    private function summary(User $donor): array
    {
        $organization = $donor->donorOrganization;
        $registration = DonorOrganization::registration($organization);
        if ($donor->is_deleted) {
            $registration['is_active'] = false;
            $registration['can_submit'] = false;
        }

        return [
            'id' => $donor->id,
            'account_name' => $donor->full_name,
            'organization_name' => $organization?->org_name,
            'business_activity' => $organization?->donor_type,
            'responsible_name' => $organization?->contact_person,
            'phone' => $organization?->phone_number ?? $donor->phone,
            'created_at' => $donor->created_at?->toIso8601String(),
            'information_updated_at' => $organization?->submitted_at?->toIso8601String(),
            'is_deleted' => (bool) $donor->is_deleted,
            'registration' => $registration,
        ];
    }

    private function privateJson(mixed $data)
    {
        return response()->json($data, headers: ['Cache-Control' => 'private, no-store']);
    }
}
