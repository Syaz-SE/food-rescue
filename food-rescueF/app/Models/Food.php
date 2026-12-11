<?php

namespace App\Models;

use App\Support\DonationQuantity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Food extends Model
{
    use HasFactory;

    protected $table = 'foods';

    public const STATUSES = ['available', 'reserved', 'completed'];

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
            if ($food->isDirty(['original_quantity', 'status'])) {
                $food->remaining_quantity = DonationQuantity::remaining($food->original_quantity, $food->status ?? 'available');
            }
        });
    }

    public function restaurant()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function request()
    {
        return $this->hasOne(FoodRequest::class, 'food_id');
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
