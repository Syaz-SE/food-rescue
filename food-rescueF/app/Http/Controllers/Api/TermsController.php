<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\TermsService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class TermsController extends Controller
{
    public function __construct(private readonly TermsService $termsService)
    {
    }

    /**
     * Public: return the current published Terms & Conditions metadata.
     */
    public function current()
    {
        return response()->json($this->termsService->currentMetadata(), headers: ['Cache-Control' => 'no-cache']);
    }

    /**
     * Authenticated: accept (or re-accept) the current Terms & Conditions version.
     */
    public function accept(Request $request)
    {
        $data = $request->validate(TermsService::acceptanceRules());

        $user = $request->user();
        $acceptance = $this->termsService->recordAcceptance($user, $data['policy_version']);

        return response()->json([
            'user' => new UserResource($user->fresh()),
            'acceptance' => $acceptance->policyDetails(),
        ]);
    }

    /**
     * Authenticated: view personal historical acceptance records.
     */
    public function history(Request $request)
    {
        try {
            $items = $request->user()
                ->termsAcceptances()
                ->orderByDesc('accepted_at')
                ->orderByDesc('id')
                ->get()
                ->map(fn ($item) => $item->policyDetails());

            return response()->json($items);
        } catch (QueryException $e) {
            if (!Schema::hasTable('terms_acceptances')) {
                return response()->json([]);
            }
            throw $e;
        }
    }

    /**
     * Admin: list active non-admin users who have not accepted the current version.
     */
    public function outdatedUsers()
    {
        $currentVersion = $this->termsService->currentVersion();
        $users = $this->termsService->outdatedUsersQuery($currentVersion)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'current_version' => $currentVersion,
            'requires_acceptance' => $this->termsService->requiresReacceptance(),
            'outdated_count' => $users->count(),
            'users' => UserResource::collection($users),
        ]);
    }

    /**
     * Admin: publish a new Terms & Conditions version and notify outdated users.
     */
    public function publish(Request $request)
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:50'],
            'requires_acceptance' => ['sometimes', 'boolean'],
            'summary' => ['nullable', 'string', 'max:1000'],
            'title' => ['nullable', 'string', 'max:255'],
            'documents' => ['sometimes', 'required', 'array:terms,privacy'],
            'documents.terms' => ['required_with:documents', 'array', 'list', 'min:1', 'max:25'],
            'documents.privacy' => ['required_with:documents', 'array', 'list', 'min:1', 'max:25'],
            'documents.*.*' => ['required', 'array:title,clauses'],
            'documents.*.*.title' => ['required', 'string', 'max:255'],
            'documents.*.*.clauses' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'documents.*.*.clauses.*' => ['required', 'string', 'max:5000'],
        ]);

        $result = $this->termsService->publishNewVersion(
            version: trim($data['version']),
            requiresAcceptance: (bool) ($data['requires_acceptance'] ?? false),
            summary: $data['summary'] ?? null,
            title: $data['title'] ?? null,
            documents: $data['documents'] ?? null,
        );

        return response()->json([
            'version' => [
                'id' => $result['version']->id,
                'version' => $result['version']->version,
                'title' => $result['version']->title,
                'summary' => $result['version']->summary,
                'requires_acceptance' => (bool) $result['version']->requires_acceptance,
                'published_at' => optional($result['version']->published_at)->toIso8601String(),
            ],
            'notified_count' => $result['notified_count'],
        ], 201);
    }
}
