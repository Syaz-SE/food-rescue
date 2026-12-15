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
        'image_url',
        'status',
        'category_id',
        'original_quantity',
        'unit',
        'prep_datetime',
        'expiry_datetime',
        'storage_temp',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'original_quantity' => 'decimal:3',
        'remaining_quantity' => 'decimal:3',
        'reserved_quantity' => 'decimal:3',
        'received_quantity' => 'decimal:3',
        'prep_datetime' => 'datetime',
        'expiry_datetime' => 'datetime',
        'storage_temp' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $food) {
            if ($food->isDirty('quantity') && !$food->isDirty(['original_quantity', 'unit'])) {
                $quantity = DonationQuantity::fromText($food->quantity);
                $food->original_quantity = $quantity['original_quantity'] ?? null;
                $food->unit = $quantity['unit'] ?? null;
            }
            if (!$food->exists || ($food->isDirty('status') && !$food->isDirty(['reserved_quantity', 'received_quantity', 'remaining_quantity'])
                && in_array($food->status, ['available', 'reserved', 'completed'], true)
                && !$food->requests()->exists())) {
                $food->remaining_quantity = DonationQuantity::remaining($food->original_quantity, $food->status ?? 'available');
                $food->reserved_quantity = $food->original_quantity === null ? null : ($food->status === 'reserved' ? $food->original_quantity : 0);
                $food->received_quantity = $food->original_quantity === null ? null : ($food->status === 'completed' ? $food->original_quantity : 0);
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

    public function expirationCondition(Carbon $at): string
    {
        return match (true) {
            $this->expiry_datetime === null => 'unknown',
            $this->expiry_datetime <= $at => 'expired',
            $this->expiry_datetime <= $at->copy()->addHours(24) => 'near_expiration',
            default => 'valid',
        };
    }

    public function scopeExpiration(Builder $query, string $condition, Carbon $at): Builder
    {
        return match ($condition) {
            'expired' => $query->where('expiry_datetime', '<=', $at),
            'near_expiration' => $query->where('expiry_datetime', '>', $at)->where('expiry_datetime', '<=', $at->copy()->addHours(24)),
            'valid' => $query->where('expiry_datetime', '>', $at->copy()->addHours(24)),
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
            return $query->whereIn('status', self::LIVE)->expiration('expired', $at);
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
}
