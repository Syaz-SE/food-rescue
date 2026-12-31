<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryResource;
use App\Http\Resources\FoodResource;
use App\Http\Resources\RequestResource;
use App\Http\Resources\UserResource;
use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\SystemAnalytic;
use App\Models\User;
use Carbon\Carbon;

class AdminController extends Controller
{
    public function overview()
    {
        $totalUsers = User::where('is_deleted', '=', false)->where('role', '!=', 'admin')->count();
        $totalRestaurants = User::where('role', '=', 'restaurant')->where('is_deleted', '=', false)->count();
        $totalBeneficiaries = User::where('role', '=', 'beneficiary')->where('is_deleted', '=', false)->count();
        $totalVolunteers = User::where('role', '=', 'volunteer')->where('is_deleted', '=', false)->count();
        $activeListings = Food::requestable(now())->count();
        $mealsSaved = 0;
        $expired = 0;
        $at = now();
        foreach (Food::select('original_quantity', 'received_quantity', 'cancelled_quantity', 'meal_equivalent', 'unit', 'status', 'expiry_datetime')->cursor() as $food) {
            $mealsSaved += $food->equivalentMeals($food->received_quantity) ?? 0;
            if ($food->currentStatus($at) === 'expired') {
                $expired += $food->equivalentMeals($food->original_quantity - $food->received_quantity - $food->cancelled_quantity) ?? 0;
            }
        }
        $mealsSaved = round($mealsSaved, 3);
        $activeDeliveries = Delivery::whereIn('status', Delivery::ACTIVE_STATUSES)->count();
        $totalRequests = FoodRequest::count();
        $completedRequests = FoodRequest::where('status', '=', 'completed')->count();
        $successRate = $totalRequests > 0 ? round($completedRequests / $totalRequests * 100, 1) : 0.0;
        $wasteReduction = $mealsSaved + $expired > 0 ? round(100 * $mealsSaved / ($mealsSaved + $expired), 1) : 0;

        return response()->json([
            'total_users' => $totalUsers,
            'total_restaurants' => $totalRestaurants,
            'total_beneficiaries' => $totalBeneficiaries,
            'total_volunteers' => $totalVolunteers,
            'active_listings' => $activeListings,
            'meals_saved' => (int) Food::where('unit', 'meal')->sum('received_quantity'),
            'rescued_meal_equivalents' => $mealsSaved,
            'active_deliveries' => $activeDeliveries,
            'success_rate' => $successRate,
            'waste_reduction_rate' => $wasteReduction,
        ]);
    }

    public function users()
    {
        $items = User::with(['donorOrganization', 'beneficiary', 'volunteer'])
            ->where('role', '!=', 'admin')
            ->latest()
            ->get();
        return UserResource::collection($items);
    }

    public function deleteUser(int $id)
    {
        $u = User::findOrFail($id);
        if ($u->role === 'admin') {
            return response()->json(['detail' => 'Cannot delete admin'], 400);
        }
        $u->is_deleted = true;
        $u->save();
        $u->tokens()->delete();
        $u->delete(); // soft delete via SoftDeletes
        return response()->json(['ok' => true]);
    }

    public function foods()
    {
        $items = Food::with(['restaurant', 'category'])->latest()->get();
        return FoodResource::collection($items);
    }

    public function requests()
    {
        $items = FoodRequest::with(['food.restaurant', 'beneficiary', 'delivery.volunteer'])->latest()->get();
        return RequestResource::collection($items);
    }

    public function deliveries()
    {
        $items = Delivery::with(['request.food.restaurant', 'request.beneficiary', 'request.delivery.volunteer', 'volunteer'])->latest()->get();
        return DeliveryResource::collection($items);
    }

    public function analytics()
    {
        $start = Carbon::today()->subDays(6);
        $snapshots = SystemAnalytic::where('date', '>=', $start)->get()
            ->keyBy(fn (SystemAnalytic $row) => $row->date->toDateString());
        $meals = FoodRequest::where('status', 'completed')->where('unit', 'meal')
            ->where('beneficiary_confirmed_at', '>=', $start)
            ->selectRaw('DATE(beneficiary_confirmed_at) as day, SUM(received_quantity) as meals')
            ->groupBy('day')->pluck('meals', 'day');

        $series = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $date = $start->copy()->addDays($offset)->toDateString();
            $series[] = $snapshots->get($date) ?? [
                'date' => $date,
                'meals_saved' => (int) $meals->get($date, 0),
                'active_deliveries' => null,
                'success_rate' => null,
                'waste_reduction_rate' => null,
            ];
        }

        return response()->json($series);
    }
}
