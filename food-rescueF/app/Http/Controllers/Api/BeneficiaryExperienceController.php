<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BeneficiaryFeedback;
use App\Models\BenefitRating;
use App\Models\FoodRequest;
use App\Models\User;
use App\Models\Volunteer;
use App\Notifications\FeedbackSubmittedNotification;
use App\Services\BeneficiaryLimits;
use App\Services\NotificationDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BeneficiaryExperienceController extends Controller
{
    public function summary(Request $request, BeneficiaryLimits $limits)
    {
        $user = $request->user();
        $profile = $user->beneficiary()->first();

        return response()->json([
            'daily_benefit_summary' => $limits->summary($user->id, $profile),
            'stats' => [
                'total_requests' => FoodRequest::where('beneficiary_id', $user->id)->count(),
                'active_requests' => FoodRequest::where('beneficiary_id', $user->id)
                    ->whereIn('status', ['pending', ...FoodRequest::RESERVED])->count(),
                'completed_requests' => FoodRequest::where('beneficiary_id', $user->id)
                    ->where('status', 'completed')->count(),
                'ratings_count' => BenefitRating::where('beneficiary_id', $user->id)->count(),
                'feedback_count' => BeneficiaryFeedback::where('beneficiary_id', $user->id)->count(),
            ],
        ]);
    }

    public function rate(Request $request, int $id)
    {
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $rating = DB::transaction(function () use ($request, $id, $data) {
            $benefit = FoodRequest::with(['food', 'delivery'])->lockForUpdate()->findOrFail($id);
            abort_unless($benefit->beneficiary_id === $request->user()->id, 403, 'You can only rate your own benefit requests.');
            abort_unless($benefit->status === 'completed', 409, 'A request can only be rated after it has been delivered to the beneficiary.');
            abort_if(BenefitRating::where('request_id', $benefit->id)->exists(), 409, 'This request has already been rated.');

            $volunteerId = $benefit->delivery?->volunteer_id;
            $created = BenefitRating::create([
                'request_id' => $benefit->id,
                'beneficiary_id' => $request->user()->id,
                'donor_id' => $benefit->food->user_id,
                'volunteer_id' => $volunteerId,
                'rating' => (int) $data['rating'],
                'comment' => isset($data['comment']) && trim($data['comment']) !== '' ? trim($data['comment']) : null,
            ]);

            if ($volunteerId !== null) {
                $avg = BenefitRating::where('volunteer_id', $volunteerId)->avg('rating');
                Volunteer::where('user_id', $volunteerId)->update([
                    'rating_avg' => $avg !== null ? round((float) $avg, 2) : null,
                ]);
            }

            return $created;
        }, 3);

        return response()->json([
            'id' => $rating->id,
            'request_id' => $rating->request_id,
            'rating' => $rating->rating,
            'comment' => $rating->comment,
            'created_at' => $rating->created_at?->toIso8601String(),
        ], 201);
    }

    public function feedbackIndex(Request $request)
    {
        $perPage = min(50, max(1, (int) $request->query('per_page', 15)));
        $paginator = BeneficiaryFeedback::with(['request.food'])
            ->where('beneficiary_id', $request->user()->id)
            ->latest()
            ->paginate($perPage);

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (BeneficiaryFeedback $f) => [
                'id' => $f->id,
                'request_id' => $f->request_id,
                'food_title' => $f->request?->food?->title,
                'subject' => $f->subject,
                'message' => $f->message,
                'status' => $f->status,
                'admin_response' => $f->admin_response,
                'reviewed_at' => $f->reviewed_at?->toIso8601String(),
                'created_at' => $f->created_at?->toIso8601String(),
            ])->values(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function feedbackStore(Request $request)
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:3', 'max:255'],
            'message' => ['required', 'string', 'min:5', 'max:2000'],
            'request_id' => ['nullable', 'integer', 'exists:requests,id'],
        ]);

        if (!empty($data['request_id'])) {
            $owned = FoodRequest::where('id', $data['request_id'])
                ->where('beneficiary_id', $request->user()->id)
                ->exists();
            abort_unless($owned, 403, 'You can only reference your own requests in feedback.');
        }

        $feedback = BeneficiaryFeedback::create([
            'beneficiary_id' => $request->user()->id,
            'request_id' => $data['request_id'] ?? null,
            'subject' => trim($data['subject']),
            'message' => trim($data['message']),
            'status' => 'open',
        ]);

        app(NotificationDispatcher::class)->sendToAdmins(
            new FeedbackSubmittedNotification($feedback),
            dedupeKey: "feedback_submitted:{$feedback->id}",
            eventType: 'beneficiary_feedback_submitted',
            subjectType: 'beneficiary_feedback',
            subjectId: $feedback->id,
        );

        return response()->json([
            'id' => $feedback->id,
            'request_id' => $feedback->request_id,
            'subject' => $feedback->subject,
            'message' => $feedback->message,
            'status' => $feedback->status,
            'created_at' => $feedback->created_at?->toIso8601String(),
        ], 201);
    }
}
