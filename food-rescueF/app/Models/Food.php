<?php

namespace App\Models;

use App\Support\DonationQuantity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Food extends Model
{
    use HasFactory;

    protected $table = 'foods';

    public const STATUSES = ['available', 'partially_reserved', 'reserved', 'partially_received', 'completed', 'cancelled', 'expired'];
    public const OPEN = ['available', 'partially_reserved', 'partially_received'];
    public const LIVE = ['available', 'partially_reserved', 'reserved', 'partially_received'];

    protected $fillable = [
        'user_id',
        'title',
        'description',
        'quantity',
        'price',
        'location',
        'pickup_latitude',
        'pickup_longitude',
        'image_url',
        'status',
        'category_id',
        'original_quantity',
        'unit',
        'prep_datetime',
        'expiry_datetime',
        'storage_temp',
        'collected_quantity',
        'meal_equivalent',
        'cancellation_reason',
        'cancelled_by',
        'cancelled_at',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'original_quantity' => 'decimal:3',
        'remaining_quantity' => 'decimal:3',
        'reserved_quantity' => 'decimal:3',
        'cancelled_quantity' => 'decimal:3',
        'collected_quantity' => 'decimal:3',
        'received_quantity' => 'decimal:3',
        'meal_equivalent' => 'decimal:3',
        'prep_datetime' => 'datetime',
        'expiry_datetime' => 'datetime',
        'cancelled_at' => 'datetime',
        'storage_temp' => 'decimal:2',
        'pickup_latitude' => 'decimal:6',
        'pickup_longitude' => 'decimal:6',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $food) {
            if ($food->isDirty('quantity') && !$food->isDirty(['original_quantity', 'unit'])) {
                $quantity = DonationQuantity::fromText($food->quantity);
                $food->original_quantity = $quantity['original_quantity'] ?? null;
                $food->unit = $quantity['unit'] ?? null;
            }
            if (($food->isDirty(['original_quantity', 'unit']) || !$food->exists) && !$food->isDirty('meal_equivalent')) {
                $food->meal_equivalent = DonationQuantity::mealEquivalent(
                    $food->original_quantity !== null ? (float) $food->original_quantity : null,
                    $food->unit
                );
            }
            if (!$food->exists || ($food->isDirty('status') && !$food->isDirty(['reserved_quantity', 'received_quantity', 'remaining_quantity'])
                && in_array($food->status, ['available', 'reserved', 'completed'], true)
                && !$food->requests()->exists())) {
                $food->remaining_quantity = DonationQuantity::remaining($food->original_quantity, $food->status ?? 'available');
                $food->reserved_quantity = $food->original_quantity === null ? null : ($food->status === 'reserved' ? $food->original_quantity : 0);
                $food->received_quantity = $food->original_quantity === null ? null : ($food->status === 'completed' ? $food->original_quantity : 0);
                $food->collected_quantity = $food->original_quantity === null ? 0 : ($food->status === 'completed' ? $food->original_quantity : 0);
            }
        });
    }

    public function restaurant()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function requests()
    {
        return $this->hasMany(FoodRequest::class, 'food_id');
    }

    public function recommendations()
    {
        return $this->hasMany(MatchingRecommendation::class, 'food_id');
    }

    public function cancellationRequests()
    {
        return $this->hasMany(DonationCancellationRequest::class, 'food_id');
    }

    public function expirationCondition(Carbon $at): string
    {
        $nearHours = (int) config('notifications.near_expiration_hours', 24);

        return match (true) {
            $this->expiry_datetime === null => 'unknown',
            $this->expiry_datetime <= $at => 'expired',
            $this->expiry_datetime <= $at->copy()->addHours($nearHours) => 'near_expiration',
            default => 'valid',
        };
    }

    public function scopeExpiration(Builder $query, string $condition, Carbon $at): Builder
    {
        $nearHours = (int) config('notifications.near_expiration_hours', 24);

        return match ($condition) {
            'expired' => $query->where('expiry_datetime', '<=', $at),
            'near_expiration' => $query->where('expiry_datetime', '>', $at)->where('expiry_datetime', '<=', $at->copy()->addHours($nearHours)),
            'valid' => $query->where('expiry_datetime', '>', $at->copy()->addHours($nearHours)),
            'unknown' => $query->whereNull('expiry_datetime'),
        };
    }

    public function currentStatus(Carbon $at): string
    {
        return in_array($this->status, self::LIVE, true) && $this->expirationCondition($at) === 'expired'
            ? 'expired' : $this->status;
    }

    public function scopeCurrentStatus(Builder $query, string $status, Carbon $at): Builder
    {
        if ($status === 'expired') {
            return $query->whereIn('status', [...self::LIVE, 'expired'])->expiration('expired', $at);
        }
        $query->where('status', $status);

        return in_array($status, self::LIVE, true) ? $query->unexpired($at) : $query;
    }

    public function scopeUnexpired(Builder $query, Carbon $at): Builder
    {
        return $query->where(fn (Builder $date) => $date->whereNull('expiry_datetime')->orWhere('expiry_datetime', '>', $at));
    }

    public function scopeRequestable(Builder $query, Carbon $at): Builder
    {
        return $query->whereIn('status', self::OPEN)->unexpired($at)
            ->where(fn (Builder $amount) => $amount->whereNull('remaining_quantity')->orWhere('remaining_quantity', '>', 0));
    }

    public function category()
    {
        return $this->belongsTo(FoodCategory::class, 'category_id');
    }

    public function donorOrganization()
    {
        return $this->belongsTo(DonorOrganization::class, 'user_id', 'user_id');
    }

    public function hasStartedReceipt(): bool
    {
        if (in_array($this->status, ['partially_received', 'completed'], true) || (float) $this->received_quantity > 0) {
            return true;
        }
        if (isset($this->completed_requests_count, $this->picked_up_deliveries_count)) {
            return (int) $this->completed_requests_count > 0 || (int) $this->picked_up_deliveries_count > 0;
        }

        return $this->requests()->where('status', 'completed')->exists()
            || $this->requests()->whereHas('delivery', fn (Builder $d) => $d->whereIn('status', ['picked_up', 'in_delivery', 'delivered']))->exists();
    }

    public function hasReservations(): bool
    {
        if ((float) $this->reserved_quantity > 0
            || (float) $this->received_quantity > 0
            || (float) $this->collected_quantity > 0) {
            return true;
        }
        if ($this->original_quantity !== null && $this->remaining_quantity !== null
            && (float) $this->remaining_quantity < (float) $this->original_quantity) {
            return true;
        }
        if (isset($this->reserved_requests_count)) {
            return (int) $this->reserved_requests_count > 0;
        }

        return $this->requests()->whereIn('status', ['accepted', 'in_progress', 'completed'])->exists();
    }

    public function isEditable(): bool
    {
        // Requirement 2.6: Editable ONLY when status is Available AND available quantity equals original (no reservations).
        return $this->currentStatus(now()) === 'available' && !$this->hasReservations();
    }

    public function canDirectCancel(): bool
    {
        // Requirement 2.7: Donor may cancel directly ONLY when no portion has been reserved.
        return !in_array($this->status, ['cancelled', 'completed'], true) && !$this->hasReservations();
    }

    public function isCancellable(): bool
    {
        if (in_array($this->status, ['cancelled', 'completed'], true)) {
            return false;
        }
        if (isset($this->active_picked_up_count)) {
            return (int) $this->active_picked_up_count === 0;
        }

        return !$this->requests()
            ->whereIn('status', ['pending', ...FoodRequest::RESERVED])
            ->whereHas('delivery', fn (Builder $d) => $d->whereIn('status', ['picked_up', 'in_delivery']))
            ->exists();
    }

    public function equivalentMeals(?float $quantity): ?float
    {
        if ($quantity === null || $quantity < 0) {
            return null;
        }
        if ($this->unit === 'meal') {
            return $quantity;
        }
        if ($this->meal_equivalent !== null && (float) $this->original_quantity > 0) {
            return round($quantity * (float) $this->meal_equivalent / (float) $this->original_quantity, 3);
        }

        return DonationQuantity::mealEquivalent($quantity, $this->unit);
    }

    public function quantityLedger(): array
    {
        if ($this->original_quantity === null) {
            return [
                'original' => null,
                'available' => null,
                'cancelled' => null,
                'reserved' => null,
                'picked_up' => null,
                'delivered' => null,
                'cumulative_collected' => null,
                'meal_equivalent' => $this->meal_equivalent !== null ? (float) $this->meal_equivalent : null,
                'is_balanced' => true,
            ];
        }

        $original = round((float) $this->original_quantity, 3);
        $available = round((float) ($this->remaining_quantity ?? 0), 3);
        $delivered = round((float) ($this->received_quantity ?? 0), 3);
        $cumulativeCollected = round((float) ($this->collected_quantity ?? 0), 3);
        $inTransit = round(max(0.0, min((float) ($this->reserved_quantity ?? 0), $cumulativeCollected - $delivered)), 3);
        $reservedPendingPickup = round(max(0.0, (float) ($this->reserved_quantity ?? 0) - $inTransit), 3);
        $cancelled = (float) $this->cancelled_quantity;
        $sum = round($cancelled + $available + $reservedPendingPickup + $inTransit + $delivered, 3);

        return [
            'original' => $original,
            'available' => $available,
            'cancelled' => $cancelled,
            'reserved' => $reservedPendingPickup,
            'picked_up' => $inTransit,
            'delivered' => $delivered,
            'cumulative_collected' => $cumulativeCollected,
            'meal_equivalent' => $this->meal_equivalent !== null
                ? (float) $this->meal_equivalent
                : DonationQuantity::mealEquivalent($original, $this->unit),
            'is_balanced' => $sum === $original && min($available, $cancelled, $reservedPendingPickup, $delivered) >= 0
                && $cumulativeCollected >= $delivered && $cumulativeCollected <= round($delivered + (float) $this->reserved_quantity + $cancelled, 3),
        ];
    }

    public function unifiedStatus(Carbon $at): string
    {
        $current = $this->currentStatus($at);
        if (in_array($current, ['cancelled', 'expired'], true)) {
            return $current;
        }
        if ($this->original_quantity === null) {
            return match ($current) {
                'completed' => 'fully_delivered',
                'reserved' => 'fully_reserved',
                'partially_reserved', 'partially_received' => 'partially_available',
                default => 'available',
            };
        }

        $original = (float) $this->original_quantity;
        $available = (float) ($this->remaining_quantity ?? 0);
        $delivered = (float) ($this->received_quantity ?? 0);

        return match (true) {
            $delivered >= round($original - (float) $this->cancelled_quantity, 3) && $delivered > 0 => 'fully_delivered',
            $available >= $original => 'available',
            $available > 0 && $available < $original => 'partially_available',
            default => 'fully_reserved',
        };
    }
}
