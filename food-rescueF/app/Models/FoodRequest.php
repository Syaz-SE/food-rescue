<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps to the `requests` table. Class is named FoodRequest to avoid clashing
 * with Illuminate\Http\Request.
 */
class FoodRequest extends Model
{
    use HasFactory;

    protected $table = 'requests';

    public const STATUSES = ['pending', 'accepted', 'in_progress', 'completed', 'rejected', 'cancelled'];
    public const RESERVED = ['accepted', 'in_progress'];

    protected $fillable = [
        'food_id',
        'beneficiary_id',
        'type',
        'notes',
        'delivery_address',
        'status',
        'requested_quantity',
        'received_quantity',
        'unit',
        'beneficiary_type',
        'rejection_reason',
    ];

    protected $casts = ['requested_quantity' => 'decimal:3', 'received_quantity' => 'decimal:3'];

    public function unreceived(): ?float
    {
        return $this->requested_quantity === null ? null : round((float) $this->requested_quantity - (float) $this->received_quantity, 3);
    }

    public function food()
    {
        return $this->belongsTo(Food::class, 'food_id');
    }

    public function beneficiary()
    {
        return $this->belongsTo(User::class, 'beneficiary_id');
    }

    public function delivery()
    {
        return $this->hasOne(Delivery::class, 'request_id');
    }

    public function rating()
    {
        return $this->hasOne(BenefitRating::class, 'request_id');
    }
}
