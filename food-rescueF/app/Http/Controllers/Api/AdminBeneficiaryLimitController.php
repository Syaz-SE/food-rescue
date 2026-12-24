<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Beneficiary;
use App\Models\User;
use App\Services\BeneficiaryLimits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminBeneficiaryLimitController extends Controller
{
    public function index(BeneficiaryLimits $limits)
    {
        return response()->json($limits->defaults());
    }

    public function updateDefault(Request $request, string $type, BeneficiaryLimits $limits)
    {
        $value = $this->value($request);
        DB::transaction(function () use ($request, $type, $value, $limits) {
            $entry = DB::table('beneficiary_daily_limits')->where('beneficiary_type', $type);
            $row = $entry->lockForUpdate()->first();
            $old = $row?->daily_limit;
            if ($row) {
                $entry->update(['daily_limit' => $value]);
            } else {
                DB::table('beneficiary_daily_limits')->insert(['beneficiary_type' => $type, 'daily_limit' => $value]);
            }
            $limits->audit($type, null, $old === null ? null : (int) $old, $value, $request->user()->id);
        });

        return $this->index($limits);
    }

    public function updateOverride(Request $request, int $id, BeneficiaryLimits $limits)
    {
        $value = $this->value($request);
        $detail = DB::transaction(function () use ($request, $id, $value, $limits) {
            $user = User::where('role', 'beneficiary')->lockForUpdate()->findOrFail($id);
            $profile = $user->beneficiary()->firstOrNew();
            $old = $profile->daily_limit;
            if ($old !== $value) {
                $profile->daily_limit = $value;
                $profile->save();
                $limits->audit($profile->beneficiary_type ?? Beneficiary::INDIVIDUAL, $profile->getKey(), $old, $value, $request->user()->id);
            }

            return $limits->describe($profile);
        });

        return response()->json($detail);
    }

    private function value(Request $request): ?int
    {
        $data = $request->validate(['daily_limit' => ['present', 'nullable', 'integer', 'between:0,2147483647']]);

        return $data['daily_limit'] === null ? null : (int) $data['daily_limit'];
    }
}
