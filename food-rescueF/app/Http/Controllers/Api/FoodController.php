<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FoodResource;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\FoodRequest;
use App\Services\FoodAllocations;
use App\Support\DonationQuantity;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FoodController extends Controller
{
    /** Public browse (available only by default, with category, status, expiration, and attribute filters). */
    public function index(Request $request)
    {
        $at = now();
        $query = Food::query()->with(['restaurant', 'category'])->where('status', '!=', 'cancelled');
        $status = $request->query('status', 'available');
        if ($status === 'available') {
            $query->requestable($at);
        } elseif ($status === 'reserved') {
            $query->whereIn('status', ['reserved', 'partially_reserved'])->unexpired($at);
        } elseif ($status === 'all') {
            // Show all non-cancelled donations across statuses
        } elseif (in_array($status, Food::STATUSES, true) && $status !== 'cancelled') {
            $query->currentStatus($status, $at);
        } else {
            return response()->json([]);
        }

        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $query->where(function ($w) use ($q) {
                $w->where('title', 'like', "%$q%")
                  ->orWhere('description', 'like', "%$q%")
                  ->orWhere('location', 'like', "%$q%")
                  ->orWhereHas('restaurant', fn ($r) => $r->where('full_name', 'like', "%$q%"));
            });
        }
        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', (int) $categoryId);
        }
        if ($expiration = $request->query('expiration')) {
            if (in_array($expiration, ['valid', 'near_expiration', 'expired', 'unknown'], true)) {
                $query->expiration($expiration, $at);
            }
        }
        if ($unit = $request->query('unit')) {
            if (in_array($unit, DonationQuantity::UNITS, true)) {
                $query->where('unit', $unit);
            }
        }
        if (($location = trim((string) $request->query('location', ''))) !== '') {
            $query->where('location', 'like', "%$location%");
        }
        if (filter_var($request->query('free_only', false), FILTER_VALIDATE_BOOLEAN)) {
            $query->where('price', '<=', 0);
        }

        $sort = $request->query('sort', 'newest');
        if ($sort === 'expiry') {
            $query->orderByRaw('CASE WHEN expiry_datetime IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('expiry_datetime', 'asc')
                ->latest();
        } elseif ($sort === 'oldest') {
            $query->oldest();
        } else {
            $query->latest();
        }

        return FoodResource::collection($query->get());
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
            'categories' => FoodCategory::orderBy('category_id')->get(['category_id', 'category_name', 'category_name_ar', 'meal_based']),
            'units' => DonationQuantity::UNITS,
        ]);
    }

    public function show($id)
    {
        $food = Food::with(['restaurant', 'category'])->where('status', '!=', 'cancelled')->findOrFail($id);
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
        // Donor write middleware wraps this call in a transaction.
        $food = Food::lockForUpdate()->findOrFail($id);
        if ($food->user_id !== $request->user()->id) {
            return response()->json(['detail' => 'Not your listing'], 403);
        }
        abort_if($food->status === 'cancelled', 409, 'A cancelled donation cannot be edited.');
        $food->fill($this->validateInput($request, $food));
        $changedAmount = $food->isDirty(['original_quantity', 'unit'])
            || ($food->original_quantity === null && $food->isDirty('quantity'));
        if ($changedAmount) {
            abort_if($food->status !== 'available' || $food->requests()->whereIn('status', ['pending', ...FoodRequest::RESERVED])->exists(),
                409, 'Quantities cannot change while requests or allocations are active.');
            $food->forceFill([
                'remaining_quantity' => $food->original_quantity,
                'reserved_quantity' => $food->original_quantity === null ? null : 0,
                'received_quantity' => $food->original_quantity === null ? null : 0,
            ]);
        } else {
            $food->quantity = $food->getRawOriginal('quantity');
        }
        if ($food->isDirty('expiry_datetime')) {
            DB::table('donation_expiration_changes')->insert([
                'food_id' => $food->id,
                'actor_id' => $request->user()->id,
                'previous_expiry' => $food->getRawOriginal('expiry_datetime'),
                'new_expiry' => $food->expiry_datetime,
                'created_at' => now(),
            ]);
            ++$food->expiry_version;
        }
        $food->save();
        return new FoodResource($food->load(['restaurant', 'category']));
    }

    public function destroy(Request $request, $id, FoodAllocations $allocations)
    {
        $food = Food::lockForUpdate()->findOrFail($id);
        if ($food->user_id !== $request->user()->id) {
            return response()->json(['detail' => 'Not your listing'], 403);
        }
        abort_if($food->status === 'completed', 409, 'A fully received donation cannot be cancelled.');
        $active = $food->requests()->whereIn('status', ['pending', ...FoodRequest::RESERVED]);
        abort_if((clone $active)->whereHas('delivery', fn ($delivery) => $delivery->where('status', 'picked_up'))->exists(),
            409, 'A picked-up delivery must be closed before cancelling the donation.');
        foreach ($active->lockForUpdate()->get() as $benefit) {
            $allocations->cancel($food, $benefit);
        }
        $food->update(['status' => 'cancelled']);
        return response()->json(['ok' => true]);
    }

    public function restaurantStats(Request $request)
    {
        $uid = $request->user()->id;
        $base = Food::where('user_id', $uid);
        return response()->json([
            'total' => (clone $base)->count(),
            'available' => (clone $base)->requestable(now())->count(),
            'reserved' => (clone $base)->where('reserved_quantity', '>', 0)->unexpired(now())->count()
                + (clone $base)->where('status', 'reserved')->whereNull('reserved_quantity')->unexpired(now())->count(),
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
        ]);
        if (isset($data['original_quantity'])) {
            $quantity = rtrim(rtrim(number_format((float) $data['original_quantity'], 3, '.', ''), '0'), '.');
            $data['quantity'] = $quantity.' '.$data['unit'];
        } else {
            $data = array_replace($data, DonationQuantity::fromText($data['quantity']) ?? ['original_quantity' => null, 'unit' => null]);
        }
        $category = $data['category_id'] ?? (array_key_exists('category_id', $data) ? null : $food?->category_id);
        if ($category && FoodCategory::findOrFail($category)->meal_based
            && ($data['unit'] !== 'meal' || floor((float) $data['original_quantity']) !== (float) $data['original_quantity'])
            && ($food === null || $category != $food->category_id || $data['quantity'] !== $food->quantity)) {
            throw ValidationException::withMessages(['original_quantity' => 'Ready meals must be entered as a whole number of meals. Each meal serves two people.']);
        }
        if ($data['unit'] === 'meal' && floor((float) $data['original_quantity']) !== (float) $data['original_quantity']
            && $data['quantity'] !== $food?->quantity) {
            throw ValidationException::withMessages(['original_quantity' => 'Enter a whole number of meals.']);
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
