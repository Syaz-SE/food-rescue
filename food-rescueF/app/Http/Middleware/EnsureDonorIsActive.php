<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureDonorIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()->role !== 'restaurant') {
            $user = $request->user();
            $beneficiaryBlocked = $user->role === 'beneficiary' && $user->beneficiary()->first()?->blocksAccess();
            $volunteerBlocked = $user->role === 'volunteer' && $user->volunteer()->first()?->blocksAccess();
            if ($user->is_deleted || $user->trashed() || $beneficiaryBlocked || $volunteerBlocked) {
                $this->endWebSession($request);

                return response()->json([
                    'detail' => 'Account inactive or registration incomplete.',
                    'code' => $beneficiaryBlocked ? 'BENEFICIARY_INACTIVE' : ($volunteerBlocked ? 'VOLUNTEER_INACTIVE' : 'ACCOUNT_INACTIVE'),
                ], 403);
            }

            return $next($request);
        }

        // The organization service locks the owner itself and cleans up uploads if its transaction fails.
        if ($request->isMethodSafe() || $request->routeIs('donor.organization.store')) {
            return $this->authorized($request->user(), $request, $next);
        }

        return DB::transaction(function () use ($request, $next) {
            // Serialize protected writes with registration submissions and administrator decisions.
            $donor = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

            return $this->authorized($donor, $request, $next);
        });
    }

    private function authorized(User $user, Request $request, Closure $next): Response
    {
        if ($user->is_deleted || $user->role !== 'restaurant' || !$user->donorOrganization()->first()?->canDonate()) {
            $this->endWebSession($request);
            return response()->json([
                'detail' => 'An approved and active donor account is required.',
                'code' => 'DONOR_INACTIVE',
            ], 403);
        }

        return $next($request);
    }

    private function endWebSession(Request $request): void
    {
        if ($request->hasSession() && Auth::guard('web')->hasUser()) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
