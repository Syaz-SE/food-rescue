<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DonorOrganization extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const INCOMPLETE = 'incomplete';

    public const LEGACY_FIELDS = [
        'organization_name' => 'org_name',
        'business_activity' => 'donor_type',
        'registration_number' => 'commercial_lic',
        'organization_address' => 'address',
        'responsible_name' => 'contact_person',
        'responsible_phone' => 'phone_number',
        'responsible_email' => 'email',
    ];

    protected $primaryKey = 'donor_id';

    protected $fillable = [
        'org_name',
        'donor_type',
        'commercial_lic',
        'address',
        'pickup_notes',
        'latitude',
        'longitude',
        'contact_person',
        'national_id',
        'phone_number',
        'email',
    ];

    protected $hidden = [
        'national_id',
        'registration_document_path',
        'identity_front_path',
        'identity_back_path',
    ];

    protected $casts = [
        'national_id' => 'encrypted',
        'latitude' => 'decimal:6',
        'longitude' => 'decimal:6',
        'is_active' => 'boolean',
        'workflow_version' => 'integer',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function canDonate(): bool
    {
        return $this->is_verified && $this->is_active;
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function foods()
    {
        return $this->hasMany(Food::class, 'user_id', 'user_id');
    }

    public function getIsVerifiedAttribute(): bool
    {
        return $this->review_status === self::APPROVED;
    }

    public function canSubmit(): bool
    {
        return $this->canDonate()
            || $this->review_status === self::REJECTED
            || ($this->review_status === self::PENDING && blank($this->address));
    }

    public static function registration(?self $organization): array
    {
        return [
            'review_status' => $organization?->review_status ?? self::INCOMPLETE,
            'is_active' => $organization?->canDonate() ?? false,
            'reason' => $organization?->status_reason,
            'version' => $organization?->workflow_version ?? 0,
            'can_submit' => $organization?->canSubmit() ?? true,
            'submitted_at' => $organization?->submitted_at?->toIso8601String(),
            'reviewed_at' => $organization?->reviewed_at?->toIso8601String(),
        ];
    }
}
