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
        'donor_confirmed_at',
        'donor_confirmed_by',
        'volunteer_confirmed_pickup_at',
        'volunteer_confirmed_delivery_at',
        'beneficiary_confirmed_at',
        'conflict_status',
        'conflict_resolution_reason',
        'conflict_resolved_by',
        'conflict_resolved_at',
        'approved_by',
        'approved_at',
        'auto_approved',
    ];

    protected $casts = [
        'requested_quantity' => 'decimal:3',
        'received_quantity' => 'decimal:3',
        'donor_confirmed_at' => 'datetime',
        'volunteer_confirmed_pickup_at' => 'datetime',
        'volunteer_confirmed_delivery_at' => 'datetime',
        'beneficiary_confirmed_at' => 'datetime',
        'conflict_resolved_at' => 'datetime',
        'approved_at' => 'datetime',
        'auto_approved' => 'boolean',
    ];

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
        return $this->hasOne(Delivery::class, 'request_id')->latestOfMany();
    }

    public function deliveries()
    {
        return $this->hasMany(Delivery::class, 'request_id');
    }

    public function conflictLogs()
    {
        return $this->hasMany(DualConfirmationConflictLog::class, 'request_id');
    }

    public function detectConflictType(): ?string
    {
        if ($this->conflict_status === 'resolved') {
            return null;
        }
        if ($this->type === 'delivery') {
            if ($this->volunteer_confirmed_delivery_at !== null && $this->beneficiary_confirmed_at === null && $this->status !== 'completed') {
                return 'volunteer_without_beneficiary';
            }
            if ($this->donor_confirmed_at !== null && $this->volunteer_confirmed_pickup_at === null) {
                return 'donor_without_volunteer';
            }
            if ($this->volunteer_confirmed_pickup_at !== null && $this->donor_confirmed_at === null && $this->conflict_status === 'open') {
                return 'volunteer_without_donor';
            }
        } elseif ($this->donor_confirmed_at !== null && $this->beneficiary_confirmed_at === null && $this->status !== 'completed') {
            return 'donor_without_beneficiary';
        }

        return $this->conflict_status === 'open' ? 'manual_conflict' : null;
    }

    public function dualConfirmationStatus(): string
    {
        if ($this->conflict_status === 'resolved') {
            return 'resolved';
        }
        if ($this->conflict_status === 'open' || $this->detectConflictType() !== null) {
            return 'conflict';
        }
        if ($this->status === 'completed' || ($this->beneficiary_confirmed_at !== null && ($this->type === 'pickup' || $this->volunteer_confirmed_delivery_at !== null))) {
            return 'confirmed';
        }
        if ($this->donor_confirmed_at || $this->volunteer_confirmed_pickup_at || $this->volunteer_confirmed_delivery_at || $this->beneficiary_confirmed_at) {
            return 'partial';
        }

        return 'pending';
    }
}
