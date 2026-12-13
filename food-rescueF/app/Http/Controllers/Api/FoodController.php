<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FoodResource;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Support\DonationQuantity;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FoodController extends Controller
{
    /** Public browse (available only by default). */
    public function index(Request $request)
    {
        $query = Food::query()->with('restaurant');
        $status = $request->query('status', 'available');
        $query->where('status', $status);

        if ($q = $request->query('q')) {
            $query->where(function ($w) use ($q) {
                $w->where('title', 'like', "%$q%")
                  ->orWhere('description', 'like', "%$q%")
                  ->orWhere('location', 'like', "%$q%");
            });
        }

        return FoodResource::collection($query->latest()->get());
    }

    /** Restaurant: my listings. */
    public function mine(Request $request)
    {
        $items = Food::with(['restaurant', 'category'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();
        return FoodResource::collection($items);
    }

    public function categories()
    {
        return response()->json([
            'categories' => FoodCategory::orderBy('category_id')->get(['category_id', 'category_name', 'category_name_ar']),
            'units' => DonationQuantity::UNITS,
        ]);
    }

    public function show($id)
    {
        $food = Food::with('restaurant')->findOrFail($id);
        return new FoodResource($food);
    }

    public function store(Request $request)
    {
        $data = $this->validateInput($request);
        $food = Food::create([
            ...$data,
            'user_id' => $request->user()->id,
            'status' => 'available',
        ]);
        return new FoodResource($food->load(['restaurant', 'category']));
    }

    public function update(Request $request, $id)
    {
        $food = Food::findOrFail($id);
        if ($food->user_id !== $request->user()->id) {
            return response()->json(['detail' => 'Not your listing'], 403);
        }
        $food->update($this->validateInput($request, $food));
        return new FoodResource($food->load(['restaurant', 'category']));
    }

    public function destroy(Request $request, $id)
    {
        $food = Food::findOrFail($id);
        if ($food->user_id !== $request->user()->id) {
            return response()->json(['detail' => 'Not your listing'], 403);
        }
        $food->delete();
        return response()->json(['ok' => true]);
    }

    public function restaurantStats(Request $request)
    {
        $uid = $request->user()->id;
        $base = Food::where('user_id', $uid);
        return response()->json([
            'total' => (clone $base)->count(),
            'available' => (clone $base)->where('status', 'available')->count(),
            'reserved' => (clone $base)->where('status', 'reserved')->count(),
            'completed' => (clone $base)->where('status', 'completed')->count(),
            'pending_requests' => \App\Models\FoodRequest::whereIn('food_id', (clone $base)->pluck('id'))
                ->where('status', 'pending')->count(),
        ]);
    }

    private function validateInput(Request $request, ?Food $food = null): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'quantity' => ['nullable', 'required_without:original_quantity', 'string', 'max:255'],
            'original_quantity' => ['nullable', 'required_with:unit', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
            'unit' => ['nullable', 'required_with:original_quantity', Rule::in(DonationQuantity::UNITS)],
            'category_id' => ['nullable', 'integer', 'exists:food_categories,category_id'],
            'prep_datetime' => ['nullable', 'date'],
            'expiry_datetime' => ['nullable', 'date'],
            'storage_temp' => ['nullable', 'numeric', 'decimal:0,2', 'between:-999.99,999.99'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'location' => ['required', 'string', 'max:255'],
            'image_url' => ['nullable', 'string', 'max:1024'],
            'status' => ['nullable', Rule::in(Food::STATUSES)],
        ]);
        if (isset($data['original_quantity'])) {
            $quantity = rtrim(rtrim(number_format((float) $data['original_quantity'], 3, '.', ''), '0'), '.');
            $data['quantity'] = $quantity.' '.$data['unit'];
        } else {
            unset($data['original_quantity'], $data['unit']);
        }
        if (!isset($data['status'])) {
            unset($data['status']);
        }
        foreach (['prep_datetime', 'expiry_datetime'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Carbon::parse($data[$field])->utc()->format('Y-m-d H:i:s');
            }
        }
        if (array_key_exists('prep_datetime', $data) || array_key_exists('expiry_datetime', $data)) {
            $dates = $data + [
                'prep_datetime' => $food?->prep_datetime?->format('Y-m-d H:i:s'),
                'expiry_datetime' => $food?->expiry_datetime?->format('Y-m-d H:i:s'),
            ];
            if (isset($dates['prep_datetime'], $dates['expiry_datetime']) && $dates['expiry_datetime'] < $dates['prep_datetime']) {
                throw ValidationException::withMessages([
                    'expiry_datetime' => 'The expiry date must be on or after the preparation date.',
                ]);
            }
        }

        return $data;
    }
}
