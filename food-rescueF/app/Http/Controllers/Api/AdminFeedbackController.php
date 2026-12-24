<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BeneficiaryFeedback;
use App\Models\BenefitRating;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminFeedbackController extends Controller
{
    public function ratings(Request $request)
    {
        $filters = $request->validate([
            'min_rating' => ['nullable', 'integer', 'between:1,5'],
            'max_rating' => ['nullable', 'integer', 'between:1,5'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = BenefitRating::with(['beneficiary', 'donor', 'volunteer', 'request.food']);

        if (isset($filters['min_rating'])) {
            $query->where('rating', '>=', (int) $filters['min_rating']);
        }
        if (isset($filters['max_rating'])) {
            $query->where('rating', '<=', (int) $filters['max_rating']);
        }
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw("LOWER(COALESCE(comment, '')) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('beneficiary', fn ($b) => $b->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term]))
                    ->orWhereHas('donor', fn ($d) => $d->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term]))
                    ->orWhereHas('request.food', fn ($f) => $f->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term]));
            });
        }

        $avg = (clone $query)->avg('rating');
        $paginator = $query->latest()->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (BenefitRating $r) => [
                'id' => $r->id,
                'request_id' => $r->request_id,
                'food_title' => $r->request?->food?->title,
                'beneficiary_id' => $r->beneficiary_id,
                'beneficiary_name' => $r->beneficiary?->full_name,
                'donor_id' => $r->donor_id,
                'donor_name' => $r->donor?->full_name,
                'volunteer_id' => $r->volunteer_id,
                'volunteer_name' => $r->volunteer?->full_name,
                'rating' => $r->rating,
                'comment' => $r->comment,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->values(),
            'average_rating' => $avg !== null ? round((float) $avg, 2) : null,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function feedbackIndex(Request $request)
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(BeneficiaryFeedback::STATUSES)],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = BeneficiaryFeedback::with(['beneficiary', 'request.food', 'reviewer']);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw("LOWER(subject) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(message) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('beneficiary', fn ($b) => $b->whereRaw("LOWER(full_name) LIKE ? ESCAPE '!'", [$term]));
            });
        }

        $paginator = $query->latest()->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (BeneficiaryFeedback $f) => [
                'id' => $f->id,
                'beneficiary_id' => $f->beneficiary_id,
                'beneficiary_name' => $f->beneficiary?->full_name,
                'beneficiary_phone' => $f->beneficiary?->phone,
                'request_id' => $f->request_id,
                'food_title' => $f->request?->food?->title,
                'subject' => $f->subject,
                'message' => $f->message,
                'status' => $f->status,
                'admin_response' => $f->admin_response,
                'reviewed_by' => $f->reviewer?->full_name,
                'reviewed_at' => $f->reviewed_at?->toIso8601String(),
                'created_at' => $f->created_at?->toIso8601String(),
            ])->values(),
            'counts' => [
                'open' => BeneficiaryFeedback::where('status', 'open')->count(),
                'reviewed' => BeneficiaryFeedback::where('status', 'reviewed')->count(),
                'resolved' => BeneficiaryFeedback::where('status', 'resolved')->count(),
            ],
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function feedbackUpdate(Request $request, int $id)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(BeneficiaryFeedback::STATUSES)],
            'admin_response' => ['nullable', 'string', 'max:2000'],
        ]);

        $feedback = BeneficiaryFeedback::with(['beneficiary', 'request.food'])->findOrFail($id);
        $feedback->update([
            'status' => $data['status'],
            'admin_response' => array_key_exists('admin_response', $data) && $data['admin_response'] !== null
                ? trim($data['admin_response'])
                : $feedback->admin_response,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        $feedback->load('reviewer');

        return response()->json([
            'id' => $feedback->id,
            'beneficiary_id' => $feedback->beneficiary_id,
            'beneficiary_name' => $feedback->beneficiary?->full_name,
            'request_id' => $feedback->request_id,
            'subject' => $feedback->subject,
            'message' => $feedback->message,
            'status' => $feedback->status,
            'admin_response' => $feedback->admin_response,
            'reviewed_by' => $feedback->reviewer?->full_name,
            'reviewed_at' => $feedback->reviewed_at?->toIso8601String(),
            'created_at' => $feedback->created_at?->toIso8601String(),
        ]);
    }
}
