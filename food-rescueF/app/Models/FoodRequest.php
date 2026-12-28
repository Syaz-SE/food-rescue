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
<<<<<<< Updated upstream
    ];

    protected $casts = ['requested_quantity' => 'decimal:3', 'received_quantity' => 'decimal:3'];
=======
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
        'expected_collection_time',
        'handover_verified_at',
        'handover_verified_by',
        'admin_reminder_count',
        'last_admin_reminder_at',
    ];

    protected $casts = [
        'requested_quantity' => 'decimal:3',
        'received_quantity' => 'decimal:3',
        'delivery_latitude' => 'decimal:6',
        'delivery_longitude' => 'decimal:6',
        'donor_confirmed_at' => 'datetime',
        'volunteer_confirmed_pickup_at' => 'datetime',
        'volunteer_confirmed_delivery_at' => 'datetime',
        'beneficiary_confirmed_at' => 'datetime',
        'conflict_resolved_at' => 'datetime',
        'approved_at' => 'datetime',
        'expected_collection_time' => 'datetime',
        'handover_verified_at' => 'datetime',
        'last_admin_reminder_at' => 'datetime',
        'admin_reminder_count' => 'integer',
        'auto_approved' => 'boolean',
    ];
>>>>>>> Stashed changes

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
<<<<<<< Updated upstream
        return $this->hasOne(Delivery::class, 'request_id');
=======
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

    public function handoverOtps()
    {
        return $this->hasMany(HandoverOtp::class, 'request_id');
    }

    public function rating()
    {
        return $this->hasOne(BenefitRating::class, 'request_id');
    }

    public function feedback()
    {
        return $this->hasMany(BeneficiaryFeedback::class, 'request_id');
    }

    public function statusHistories()
    {
        return $this->hasMany(RequestStatusHistory::class, 'request_id')->orderBy('created_at')->orderBy('id');
    }

    /**
     * Requirement 3.5: Beneficiary may cancel ONLY while under review (pending) or approved/reserved,
     * and strictly BEFORE donor handover confirmation or pickup.
     */
    public function canBeCancelledByBeneficiary(): bool
    {
        if (!in_array($this->status, ['pending', ...self::RESERVED], true)) {
            return false;
        }
        if ($this->handover_verified_at !== null || $this->donor_confirmed_at !== null) {
            return false;
        }
        if (in_array($this->delivery?->status, ['picked_up', 'in_delivery', 'delivered'], true)) {
            return false;
        }

        return true;
    }

    /**
     * Unified 4-stage donor/platform tracking stage (Requirement 3.3):
     * 1. reserved
     * 2. received_from_donor
     * 3. in_delivery
     * 4. delivered_to_beneficiary
     */
    public function trackingStage(): string
    {
        if (in_array($this->status, ['pending', 'rejected', 'cancelled'], true)) {
            return $this->status;
        }
        $delivery = $this->delivery;
        if ($this->status === 'completed' || $delivery?->status === 'delivered') {
            return 'delivered_to_beneficiary';
        }
        if ($this->type === 'delivery' && $delivery?->status === 'in_delivery') {
            return 'in_delivery';
        }
        if ($this->handover_verified_at !== null || $delivery?->status === 'picked_up' || $this->volunteer_confirmed_pickup_at !== null) {
            return 'received_from_donor';
        }

        return 'reserved';
    }

    public function trackingTimeline(): array
    {
        $delivery = $this->delivery;

        return [
            'reserved_at' => ($this->approved_at ?? (in_array($this->status, ['accepted', 'in_progress', 'completed'], true) ? $this->updated_at : null))?->toIso8601String(),
            'received_from_donor_at' => ($this->handover_verified_at ?? $delivery?->picked_up_at ?? $this->volunteer_confirmed_pickup_at)?->toIso8601String(),
            'in_delivery_at' => ($delivery?->status === 'in_delivery' ? $delivery->updated_at : ($delivery?->status === 'delivered' ? $delivery->picked_up_at : null))?->toIso8601String(),
            'delivered_to_beneficiary_at' => ($delivery?->delivered_at ?? $this->beneficiary_confirmed_at ?? ($this->status === 'completed' ? $this->updated_at : null))?->toIso8601String(),
        ];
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
>>>>>>> Stashed changes
    }
}
