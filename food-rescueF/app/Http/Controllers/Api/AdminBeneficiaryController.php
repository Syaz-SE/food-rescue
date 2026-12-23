<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RequestResource;
use App\Models\Beneficiary;
use App\Models\FoodRequest;
use App\Models\User;
use App\Services\BeneficiaryRegistrationService;
use App\Services\BeneficiaryLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminBeneficiaryController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', Rule::in(Beneficiary::TYPES)],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'review_status' => ['nullable', Rule::in([Beneficiary::INCOMPLETE, Beneficiary::PENDING, Beneficiary::APPROVED, Beneficiary::REJECTED, Beneficiary::LEGACY])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $users = $this->beneficiaries();
        if (($search = $filters['search'] ?? '') !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $users->where(fn (Builder $query) => $query
                ->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('beneficiary', fn (Builder $profile) => $profile
                    ->whereRaw("LOWER(org_name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(contact_person) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("phone_number LIKE ? ESCAPE '!'", [$term])));
        }
        if (isset($filters['type'])) {
            $users->whereHas('beneficiary', fn (Builder $profile) => $profile->where('beneficiary_type', $filters['type']));
        }
        if (isset($filters['status'])) {
            $active = fn (Builder $query) => $query->whereNull('users.deleted_at')->where('is_deleted', false)
                ->whereDoesntHave('beneficiary', fn (Builder $profile) => $profile->blocksAccess());
            $filters['status'] === 'active' ? $users->where($active) : $users->whereNot($active);
        }
        $review = $filters['review_status'] ?? null;
        if ($review === Beneficiary::LEGACY) {
            $users->whereDoesntHave('beneficiary', fn (Builder $profile) => $profile->whereNotNull('review_status')
                ->orWhereIn('beneficiary_type', Beneficiary::INSTITUTIONS));
        } elseif ($review !== null) {
            $users->whereHas('beneficiary', function (Builder $profile) use ($review) {
                $profile->where('review_status', $review);
                if ($review === Beneficiary::INCOMPLETE) {
                    $profile->orWhere(fn (Builder $legacy) => $legacy->whereNull('review_status')
                        ->whereIn('beneficiary_type', Beneficiary::INSTITUTIONS));
                }
            });
        }

        return $this->privateJson($users->latest()->orderByDesc('id')->paginate(25)->through($this->summary(...))->toArray());
    }

    public function show(int $id, BeneficiaryRegistrationService $service)
    {
        $user = $this->beneficiaries()->findOrFail($id);
        $profile = $user->beneficiary;
        $summary = $this->summary($user);
        $summary['registration']['reason'] = $profile?->status_reason;
        $limits = app(BeneficiaryLimits::class);
        $recentRequests = FoodRequest::with(['food.restaurant', 'delivery.volunteer'])
            ->where('beneficiary_id', $user->id)
            ->latest()
            ->limit(25)
            ->get();

        return $this->privateJson($summary + [
            'account_email' => $user->email,
            'phone_number' => $profile?->phone_number ?? $user->phone,
            'profile' => $profile?->only([...BeneficiaryRegistrationService::PROFILE_FIELDS, 'national_id', 'priority_level', 'is_verified', 'reviewed_by']),
            'daily_limits' => $limits->describe($profile),
            'daily_consumed_meals' => $limits->consumedToday($user->id),
            'requests_history' => RequestResource::collection($recentRequests)->resolve(),
            'documents' => $profile ? $service->documents($profile) : [],
        ]);
    }

    public function document(Request $request, int $id, string $document, BeneficiaryRegistrationService $service)
    {
        $data = $request->validate(['version' => ['sometimes', 'integer', 'min:0']]);
        $profile = $this->beneficiaries()->findOrFail($id)->beneficiary;
        abort_if(isset($data['version']) && $profile?->workflow_version !== (int) $data['version'], 409);

        return $service->download($profile, $document);
    }

    public function review(Request $request, int $id, BeneficiaryRegistrationService $service)
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['required_if:decision,reject', 'nullable', 'string', 'max:1000'],
            'version' => ['required', 'integer', 'min:1'],
            'priority_level' => ['sometimes', 'nullable', Rule::in(['high', 'medium', 'normal', 'low'])],
        ]);

        $service->review(
            $id,
            (int) $data['version'],
            $data['decision'] === 'approve',
            $data['reason'] ?? null,
            $request->user(),
            $data['priority_level'] ?? null
        );

        return $this->show($id, $service);
    }

    public function updateNeedLevel(Request $request, int $id, BeneficiaryRegistrationService $service)
    {
        $data = $request->validate([
            'priority_level' => ['required', Rule::in(['high', 'medium', 'normal', 'low'])],
        ]);
        $user = $this->beneficiaries()->findOrFail($id);
        $profile = $user->beneficiary()->firstOrNew();
        if (!$profile->exists) {
            $profile->beneficiary_type = Beneficiary::INDIVIDUAL;
        }
        $profile->priority_level = $data['priority_level'];
        $profile->save();
        $user->touch();

        return $this->show($id, $service);
    }

    private function beneficiaries(): Builder
    {
        return User::withTrashed()->where('role', 'beneficiary')->with('beneficiary');
    }

    private function summary(User $user): array
    {
        $profile = $user->beneficiary;
        $registration = ($profile ?? new Beneficiary)->registration();
        unset($registration['reason']);
        $allowed = !$user->is_deleted && !$user->trashed();
        $registration['is_active'] = $allowed && !$profile?->blocksAccess();

        return [
            'id' => $user->id,
            'name' => $profile?->org_name ?? $profile?->full_name ?? $user->full_name,
            'account_name' => $user->full_name,
            'beneficiary_type' => $profile?->beneficiary_type,
            'priority_level' => $profile?->priority_level ?? 'normal',
            'phone_number' => $profile?->phone_number ?? $user->phone,
            'address' => $profile?->address,
            'created_at' => $user->created_at?->toIso8601String(),
            'registration' => $registration,
            'can_review' => $allowed && $profile?->review_status === Beneficiary::PENDING,
        ];
    }

    private function privateJson(array $data)
    {
        return response()->json($data, headers: ['Cache-Control' => 'private, no-store']);
    }
}
