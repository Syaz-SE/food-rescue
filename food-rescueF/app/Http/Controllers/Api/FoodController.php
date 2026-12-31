<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FoodResource;
use App\Models\DonationCancellationRequest;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\FoodRequest;
use App\Models\User;
use App\Notifications\CancellationRequestSubmittedNotification;
use App\Notifications\DonationCancelledNotification;
use App\Services\FoodAllocations;
use App\Services\NotificationDispatcher;
use App\Support\DonationQuantity;
use App\Support\GeoDistance;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FoodController extends Controller
{
    private const IMAGE_DISK = 'public';
    private const IMAGE_DIRECTORY = 'foods';
    /** Public & beneficiary browse: unauthenticated users only see requestable (available + unexpired) donations. */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'max_distance_km' => ['nullable', 'numeric', 'min:0.5', 'max:500'],
            'use_registered_location' => ['nullable', 'boolean'],
        ]);

        if (($request->filled('latitude') && !$request->filled('longitude')) || (!$request->filled('latitude') && $request->filled('longitude'))) {
            throw ValidationException::withMessages([
                'latitude' => 'Both latitude and longitude must be provided together.',
            ]);
        }

        $at = now();
        $user = $request->user('sanctum');
        $query = Food::query()->with(['restaurant', 'category', 'donorOrganization']);

        if (!$user || $user->role === 'beneficiary') {
            // Strictly restrict public & beneficiary browsing to requestable (available/open & unexpired) donations.
            $query->requestable($at);
        } else {
            $status = $request->query('status', 'available');
            if ($status === 'available') {
                $query->requestable($at);
            } elseif (in_array($status, Food::STATUSES, true)) {
                $query->currentStatus($status, $at);
                if ($user->role !== 'admin') {
                    $query->where(function ($visible) use ($user, $at) {
                        $visible->where(fn ($public) => $public->requestable($at));
                        if ($user->role === 'restaurant') {
                            $visible->orWhere('user_id', $user->id);
                        } elseif ($user->role === 'volunteer') {
                            $visible->orWhereHas('requests.delivery', fn ($delivery) => $delivery->where('volunteer_id', $user->id));
                        }
                    });
                }
            } else {
                return response()->json([]);
            }
        }

        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', (int) $categoryId);
        }
        if ($expiration = $request->query('expiration')) {
            if (in_array($expiration, ['valid', 'near_expiration'], true)) {
                $query->expiration($expiration, $at);
            }
        }

        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $term = '%'.strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])
                  ->orWhereRaw("LOWER(description) LIKE ? ESCAPE '!'", [$term])
                  ->orWhereRaw("LOWER(location) LIKE ? ESCAPE '!'", [$term]);
            });
        }

        $originLat = isset($filters['latitude']) ? (float) $filters['latitude'] : null;
        $originLng = isset($filters['longitude']) ? (float) $filters['longitude'] : null;

        if ($originLat === null && $user && $user->role === 'beneficiary') {
            $beneficiary = $user->beneficiary()->first();
            if ($beneficiary && GeoDistance::validCoordinates($beneficiary->latitude, $beneficiary->longitude)) {
                $originLat = (float) $beneficiary->latitude;
                $originLng = (float) $beneficiary->longitude;
            }
        }

        $maxDistanceKm = isset($filters['max_distance_km']) ? (float) $filters['max_distance_km'] : null;
        if (($maxDistanceKm !== null || $request->boolean('use_registered_location')) && ($originLat === null || $originLng === null)) {
            throw ValidationException::withMessages([
                'latitude' => 'Provide valid geographic coordinates or save your location in your profile to filter by distance.',
            ]);
        }

        $items = $query->latest()->get();

        if ($originLat !== null && $originLng !== null) {
            foreach ($items as $food) {
                $foodLat = $food->pickup_latitude ?? $food->donorOrganization?->latitude;
                $foodLng = $food->pickup_longitude ?? $food->donorOrganization?->longitude;
                if (GeoDistance::validCoordinates($foodLat, $foodLng)) {
                    $food->setAttribute('distance_km', GeoDistance::km($originLat, $originLng, (float) $foodLat, (float) $foodLng));
                } else {
                    $food->setAttribute('distance_km', null);
                }
            }

            if ($maxDistanceKm !== null) {
                $items = $items
                    ->filter(fn (Food $food) => $food->distance_km !== null && (float) $food->distance_km <= $maxDistanceKm)
                    ->sortBy(fn (Food $food) => [$food->distance_km, -($food->created_at?->getTimestamp() ?? 0)])
                    ->values();
            }
        }

        return FoodResource::collection($items);
    }

    /** Restaurant: my listings with optional search, category, status, expiration filters, and action flags. */
    public function mine(Request $request)
    {
        $at = now();
        $query = Food::with(['restaurant', 'category', 'cancellationRequests'])
            ->withCount([
                'requests',
                'requests as pending_requests_count' => fn ($q) => $q->where('status', 'pending'),
                'requests as reserved_requests_count' => fn ($q) => $q->whereIn('status', ['accepted', 'in_progress', 'completed']),
                'requests as completed_requests_count' => fn ($q) => $q->where('status', 'completed'),
                'requests as picked_up_deliveries_count' => fn ($q) => $q->whereHas('delivery', fn ($d) => $d->whereIn('status', ['picked_up', 'in_delivery', 'delivered'])),
                'requests as active_picked_up_count' => fn ($q) => $q->whereIn('status', ['pending', ...FoodRequest::RESERVED])
                    ->whereHas('delivery', fn ($d) => $d->whereIn('status', ['picked_up', 'in_delivery'])),
            ])
            ->where('user_id', $request->user()->id);

        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $term = '%'.strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($w) use ($term) {
                $w->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(description) LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(location) LIKE ? ESCAPE '!'", [$term]);
            });
        }
        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', (int) $categoryId);
        }
        if ($status = $request->query('status')) {
            if (in_array($status, Food::STATUSES, true)) {
                $query->currentStatus($status, $at);
            }
        }
        if ($expiration = $request->query('expiration')) {
            if (in_array($expiration, ['valid', 'near_expiration', 'expired', 'unknown'], true)) {
                $query->expiration($expiration, $at);
            }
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

    public function categories()
    {
        return response()->json([
            'categories' => FoodCategory::orderBy('category_id')->get(['category_id', 'category_name', 'category_name_ar', 'meal_based']),
            'units' => DonationQuantity::UNITS,
        ]);
    }

    public function show(Request $request, $id)
    {
        $at = now();
        $user = $request->user('sanctum');
        $food = Food::with(['restaurant', 'category', 'donorOrganization'])->findOrFail($id);

        $isRequestable = in_array($food->currentStatus($at), Food::OPEN, true)
            && ($food->remaining_quantity === null || (float) $food->remaining_quantity > 0);

        if (!$user) {
            abort_unless($isRequestable, 404);
        } elseif ($user->role !== 'admin') {
            $isOwner = $user->role === 'restaurant' && $food->user_id === $user->id;
            $hasRequest = $user->role === 'beneficiary' && $food->requests()->where('beneficiary_id', $user->id)->exists();
            $hasDelivery = $user->role === 'volunteer' && $food->requests()->whereHas('delivery', fn ($d) => $d->where('volunteer_id', $user->id))->exists();
            abort_unless($isRequestable || $isOwner || $hasRequest || $hasDelivery, 404);
        }

        if ($user && $user->role === 'beneficiary') {
            $beneficiary = $user->beneficiary()->first();
            $foodLat = $food->pickup_latitude ?? $food->donorOrganization?->latitude;
            $foodLng = $food->pickup_longitude ?? $food->donorOrganization?->longitude;
            if ($beneficiary
                && GeoDistance::validCoordinates($beneficiary->latitude, $beneficiary->longitude)
                && GeoDistance::validCoordinates($foodLat, $foodLng)) {
                $food->setAttribute(
                    'distance_km',
                    GeoDistance::km((float) $beneficiary->latitude, (float) $beneficiary->longitude, (float) $foodLat, (float) $foodLng)
                );
            }
        }

        return new FoodResource($food);
    }

    public function store(Request $request)
    {
        $data = $this->validateInput($request);
        $uploadedPath = null;

        try {
            if ($request->hasFile('image')) {
                $uploadedPath = $this->storeUploadedImage($request->file('image'));
                $data['image_url'] = '/storage/' . $uploadedPath;
            }

            $food = Food::create([
                ...$data,
                'user_id' => $request->user()->id,
                'status' => 'available',
            ]);
        } catch (Throwable $e) {
            if ($uploadedPath !== null) {
                Storage::disk(self::IMAGE_DISK)->delete($uploadedPath);
            }
            throw $e;
        }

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
        // Requirement 2.6: Direct editing is permitted ONLY when status is Available and no portion has been reserved.
        abort_unless($food->isEditable(), 409, 'A donation can only be edited while its status is Available and no portion has been reserved.');

        $data = $this->validateInput($request, $food);
        $removeImage = $request->boolean('remove_image');
        $previousLocalImage = $this->localImagePath($food->image_url);
        $uploadedPath = null;

        try {
            if ($request->hasFile('image')) {
                $uploadedPath = $this->storeUploadedImage($request->file('image'));
                $data['image_url'] = '/storage/' . $uploadedPath;
            } elseif ($removeImage) {
                $data['image_url'] = null;
            }

            $food->fill($data);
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
        } catch (Throwable $e) {
            if ($uploadedPath !== null) {
                Storage::disk(self::IMAGE_DISK)->delete($uploadedPath);
            }
            throw $e;
        }

        if (($uploadedPath !== null || $removeImage) && $previousLocalImage !== null && $previousLocalImage !== $uploadedPath) {
            DB::afterCommit(function () use ($previousLocalImage) {
                Storage::disk(self::IMAGE_DISK)->delete($previousLocalImage);
            });
        }

        return new FoodResource($food->load(['restaurant', 'category']));
    }

    public function destroy(Request $request, $id, FoodAllocations $allocations)
    {
        $food = Food::lockForUpdate()->findOrFail($id);
        if ($food->user_id !== $request->user()->id) {
            return response()->json(['detail' => 'Not your listing'], 403);
        }
        abort_if(in_array($food->status, ['cancelled', 'completed'], true), 409, 'This donation is already closed.');
        // Requirement 2.7: If any portion has been reserved, donor must submit a cancellation request to the administrator.
        abort_if($food->hasReservations(), 409, 'Reserved donations cannot be cancelled directly. Submit a cancellation request to the administrator.');
        $active = $food->requests()->whereIn('status', ['pending', ...FoodRequest::RESERVED]);
        abort_if((clone $active)->whereHas('delivery', fn ($delivery) => $delivery->whereIn('status', ['picked_up', 'in_delivery']))->exists(),
            409, 'A picked-up delivery must be closed before cancelling the donation.');
        $cancelledBeneficiaries = collect();
        foreach ($active->with('beneficiary')->lockForUpdate()->get() as $benefit) {
            if ($benefit->beneficiary) {
                $cancelledBeneficiaries->push($benefit->beneficiary);
            }
            $allocations->cancel($food, $benefit);
        }
        $food->forceFill([
            'status' => 'cancelled',
            'cancelled_quantity' => $food->original_quantity ?? 0,
            'remaining_quantity' => $food->original_quantity === null ? null : 0,
            'reserved_quantity' => $food->original_quantity === null ? null : 0,
            'cancelled_by' => $request->user()->id,
            'cancelled_at' => now(),
        ])->save();

        $freshFood = $food->fresh();
        $dispatcher = app(NotificationDispatcher::class);
        if ($cancelledBeneficiaries->isNotEmpty()) {
            $dispatcher->send(
                $cancelledBeneficiaries,
                new DonationCancelledNotification($freshFood, 'all', 'Cancelled by donor', 'beneficiary', 'restaurant'),
                dedupeKey: "donation_direct_cancel:{$freshFood->id}:beneficiaries",
                eventType: 'donation_cancelled',
                subjectType: 'food',
                subjectId: $freshFood->id,
            );
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Requirement 2.7 Case 2: Submit a cancellation request to the administrator when a donation has reservations.
     */
    public function submitCancellationRequest(Request $request, int $id)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $cancellationRequest = DB::transaction(function () use ($request, $id, $data) {
            $food = Food::lockForUpdate()->findOrFail($id);
            abort_unless($food->user_id === $request->user()->id, 403, 'Not your listing');
            abort_if(in_array($food->status, ['cancelled', 'completed'], true), 409, 'This donation is already finalized.');
            abort_unless($food->hasReservations(), 409, 'Unreserved donations can be cancelled directly.');
            abort_if(
                DonationCancellationRequest::where('food_id', $food->id)->where('status', 'pending')->exists(),
                409,
                'A cancellation request is already pending administrator review.'
            );

            return DonationCancellationRequest::create([
                'food_id' => $food->id,
                'donor_id' => $request->user()->id,
                'reason' => trim($data['reason']),
                'status' => 'pending',
            ]);
        });

        $cancellationRequest->load('food');
        app(NotificationDispatcher::class)->sendToAdmins(
            new CancellationRequestSubmittedNotification($cancellationRequest),
            dedupeKey: "cancellation_request_submitted:{$cancellationRequest->id}",
            eventType: 'donation_cancellation_requested',
            subjectType: 'food',
            subjectId: $cancellationRequest->food_id,
        );

        return response()->json($cancellationRequest, 201);
    }

    public function restaurantStats(Request $request)
    {
        $uid = $request->user()->id;
        $at = now();
        $base = Food::where('user_id', $uid);
        $foodIds = (clone $base)->pluck('id');

        return response()->json([
            'total' => (clone $base)->count(),
            'available' => (clone $base)->requestable($at)->count(),
            'reserved' => (clone $base)->where('reserved_quantity', '>', 0)->unexpired($at)->count()
                + (clone $base)->where('status', 'reserved')->whereNull('reserved_quantity')->unexpired($at)->count(),
            'partially_received' => (clone $base)->where('status', 'partially_received')->unexpired($at)->count(),
            'completed' => (clone $base)->where('status', 'completed')->count(),
            'near_expiration' => (clone $base)->whereIn('status', Food::LIVE)->expiration('near_expiration', $at)->count(),
            'expired' => (clone $base)->currentStatus('expired', $at)->count(),
            'cancelled' => (clone $base)->where('status', 'cancelled')->count(),
            'pending_requests' => FoodRequest::whereIn('food_id', $foodIds)->where('status', 'pending')->count(),
            'active_deliveries' => FoodRequest::whereIn('food_id', $foodIds)
                ->where('type', 'delivery')
                ->whereIn('status', ['accepted', 'in_progress'])
                ->count(),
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
            'meal_equivalent' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,999999999.999'],
            'category_id' => ['nullable', 'integer', 'exists:food_categories,category_id'],
            'prep_datetime' => ['nullable', 'date'],
            'expiry_datetime' => $food === null ? ['required', 'date'] : ['nullable', 'date'],
            'storage_temp' => ['nullable', 'numeric', 'decimal:0,2', 'between:-999.99,999.99'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'location' => ['required', 'string', 'max:255'],
            'pickup_latitude' => ['nullable', 'numeric', 'between:-90,90', 'decimal:0,6'],
            'pickup_longitude' => ['nullable', 'numeric', 'between:-180,180', 'decimal:0,6'],
            'image' => ['nullable', 'file', 'image', 'mimetypes:image/jpeg,image/png,image/webp', 'extensions:jpg,jpeg,png,webp', 'dimensions:min_width=1,min_height=1', 'max:5120'],
            'remove_image' => ['nullable', 'boolean'],
            'image_url' => ['nullable', 'string', 'max:1024', function ($attribute, $value, $fail) {
                if ($value === null || trim($value) === '') {
                    return;
                }
                $trimmed = trim($value);
                $isSafeHttp = filter_var($trimmed, FILTER_VALIDATE_URL) !== false
                    && in_array(strtolower((string) parse_url($trimmed, PHP_URL_SCHEME)), ['http', 'https'], true);
                $isSafeRelative = str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//');
                if (!$isSafeHttp && !$isSafeRelative) {
                    $fail('The image URL must be a valid http(s) URL or safe relative path.');
                }
            }],
        ]);
        unset($data['image'], $data['remove_image']);
        if ($food === null) {
            $data['price'] = $data['price'] ?? 0;
        } elseif (array_key_exists('price', $data) && $data['price'] === null) {
            $data['price'] = 0;
        }
        if (isset($data['original_quantity'])) {
            $quantity = rtrim(rtrim(number_format((float) $data['original_quantity'], 3, '.', ''), '0'), '.');
            $data['quantity'] = $quantity.' '.$data['unit'];
        } else {
            $data = array_replace($data, DonationQuantity::fromText($data['quantity']) ?? ['original_quantity' => null, 'unit' => null]);
        }
        if ($data['unit'] === 'meal' && isset($data['original_quantity'])) {
            // Ready-made meals: 1 meal serves two people, so meal equivalent equals original_quantity.
            $data['meal_equivalent'] = (float) $data['original_quantity'];
        } elseif (!isset($data['meal_equivalent']) && isset($data['original_quantity'], $data['unit'])) {
            $data['meal_equivalent'] = DonationQuantity::mealEquivalent((float) $data['original_quantity'], $data['unit']);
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
        if (!empty($data['expiry_datetime'])) {
            $newExpiry = Carbon::parse($data['expiry_datetime'], 'UTC');
            $previousExpiry = $food?->expiry_datetime?->copy()->utc();
            $expiryChanged = $previousExpiry === null || !$newExpiry->equalTo($previousExpiry);
            if ($expiryChanged && $newExpiry->lte(now()->utc())) {
                throw ValidationException::withMessages([
                    'expiry_datetime' => 'The expiry date must be in the future.',
                ]);
            }
        }

        return $data;
    }

    private function storeUploadedImage(UploadedFile $file): string
    {
        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw ValidationException::withMessages([
                'image' => 'The food image must be a JPG, PNG, or WebP file.',
            ]),
        };

        $name = Str::uuid() . '.' . $extension;
        $path = Storage::disk(self::IMAGE_DISK)->putFileAs(self::IMAGE_DIRECTORY, $file, $name);
        if (!is_string($path) || $path === '') {
            throw new RuntimeException('Food image upload failed.');
        }

        return $path;
    }

    private function localImagePath(?string $imageUrl): ?string
    {
        if (!is_string($imageUrl)) {
            return null;
        }
        $prefix = '/storage/' . self::IMAGE_DIRECTORY . '/';
        if (!str_starts_with($imageUrl, $prefix)) {
            return null;
        }
        $filename = substr($imageUrl, strlen($prefix));
        if (!preg_match('/\A[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)\z/i', $filename)) {
            return null;
        }

        return self::IMAGE_DIRECTORY . '/' . $filename;
    }
}
