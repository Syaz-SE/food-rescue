<?php

namespace App\Http\Middleware;

use App\Services\TermsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTermsAccepted
{
    public function __construct(private readonly TermsService $termsService)
    {
    }

    /**
     * Block access to protected platform features when a newly published
     * Terms & Conditions version requires renewed user acceptance.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $this->termsService->userNeedsReacceptance($user)) {
            return response()->json([
                'detail' => 'Review and accept the current Terms and Conditions and Privacy Policy to continue.',
                'code' => 'TERMS_ACCEPTANCE_REQUIRED',
                'current_version' => $this->termsService->currentVersion(),
            ], 403);
        }

        return $next($request);
    }
}
