<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Beneficiary extends Model
{
    public const INCOMPLETE = 'incomplete';
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const LEGACY = 'legacy';
    public const INDIVIDUAL = 'individual';
    public const ASSOCIATION = 'association';
    public const ORGANIZATION = 'organization';
    public const INSTITUTIONS = [self::ASSOCIATION, self::ORGANIZATION];
    public const TYPES = [self::INDIVIDUAL, ...self::INSTITUTIONS];

    protected $primaryKey = 'beneficiary_id';

    protected $fillable = [
        'org_name', 'beneficiary_type', 'family_members_count', 'priority_level',
        'daily_limit', 'license_number', 'contact_person', 'phone_number', 'address',
        'latitude', 'longitude', 'is_verified',
    ];

    protected $casts = [
        'family_members_count' => 'integer',
        'daily_limit' => 'integer',
        'is_verified' => 'boolean',
        'national_id' => 'encrypted',
        'people_served' => 'integer',
        'latitude' => 'decimal:6',
        'longitude' => 'decimal:6',
        'workflow_version' => 'integer',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    protected $hidden = ['national_id', 'identity_front_path', 'identity_back_path', 'registration_document_path', 'official_letter_path'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reviewStatus(): string
    {
        return $this->review_status ?? (in_array($this->beneficiary_type, self::INSTITUTIONS, true) ? self::INCOMPLETE : self::LEGACY);
    }

    public function blocksAccess(): bool
    {
        return in_array($this->review_status, [self::INCOMPLETE, self::PENDING, self::REJECTED], true)
            || (in_array($this->beneficiary_type, self::INSTITUTIONS, true) && $this->review_status !== self::APPROVED);
    }

    public function scopeBlocksAccess(Builder $query): Builder
    {
        return $query->where(fn (Builder $status) => $status
            ->whereIn('review_status', [self::INCOMPLETE, self::PENDING, self::REJECTED])
            ->orWhere(fn (Builder $association) => $association->whereIn('beneficiary_type', self::INSTITUTIONS)
                ->where(fn (Builder $review) => $review->whereNull('review_status')->orWhere('review_status', '!=', self::APPROVED))));
    }

    public function canSubmit(): bool
    {
        return in_array($this->reviewStatus(), [self::INCOMPLETE, self::REJECTED, self::LEGACY], true);
    }

    public function registration(): array
    {
        return [
            'review_status' => $this->reviewStatus(),
            'is_active' => !$this->blocksAccess() && $this->reviewStatus() !== self::LEGACY,
            'reason' => $this->status_reason,
            'version' => $this->workflow_version ?? 0,
            'can_submit' => $this->canSubmit(),
            'beneficiary_type' => $this->beneficiary_type,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
        ];
    }
}
