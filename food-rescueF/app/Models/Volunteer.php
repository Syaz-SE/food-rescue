<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Volunteer extends Model
{
    public const INCOMPLETE = 'incomplete';
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const LEGACY = 'legacy';

    protected $primaryKey = 'volunteer_id';

    protected $fillable = [
        'full_name',
        'vehicle_type',
        'vehicle_capacity',
        'has_refrigeration',
        'license_number',
        'phone_number',
        'address',
        'latitude',
        'longitude',
        'availability_status',
    ];

    protected $casts = [
        'vehicle_capacity' => 'integer',
        'has_refrigeration' => 'boolean',
        'rating_avg' => 'decimal:2',
        'national_id' => 'encrypted',
        'latitude' => 'decimal:6',
        'longitude' => 'decimal:6',
        'workflow_version' => 'integer',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    protected $hidden = [
        'national_id',
        'identity_front_path',
        'identity_back_path',
        'driving_license_path',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reviewStatus(): string
    {
        return $this->review_status ?? self::LEGACY;
    }

    public function blocksAccess(): bool
    {
        return in_array($this->review_status, [self::INCOMPLETE, self::PENDING, self::REJECTED], true);
    }

    public function scopeBlocksAccess(Builder $query): Builder
    {
        return $query->whereIn('review_status', [self::INCOMPLETE, self::PENDING, self::REJECTED]);
    }

    public function canSubmit(): bool
    {
        return in_array($this->reviewStatus(), [self::INCOMPLETE, self::REJECTED, self::LEGACY], true);
    }

    public function registration(): array
    {
        return [
            'role' => 'volunteer',
            'review_status' => $this->reviewStatus(),
            'is_active' => !$this->blocksAccess() && $this->reviewStatus() !== self::LEGACY,
            'reason' => $this->status_reason,
            'version' => $this->workflow_version ?? 0,
            'can_submit' => $this->canSubmit(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
        ];
    }
}
