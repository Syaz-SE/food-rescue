<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TermsAcceptance extends Model
{
    use HasFactory;

    protected $table = 'terms_acceptances';

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'terms_version',
        'accepted_at',
        'terms_accepted',
        'privacy_policy_accepted',
    ];

    protected $casts = [
        'accepted_at' => 'datetime',
        'created_at' => 'datetime',
        'terms_accepted' => 'boolean',
        'privacy_policy_accepted' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeExplicitForVersion(Builder $query, string $version): Builder
    {
        return $query->where('terms_version', $version)
            ->where('terms_accepted', true)->where('privacy_policy_accepted', true);
    }

    public function policyDetails(): array
    {
        return [
            'id' => $this->id,
            'terms_version' => $this->terms_version,
            'policy_version' => $this->terms_version,
            'terms_accepted' => $this->terms_accepted,
            'privacy_policy_accepted' => $this->privacy_policy_accepted,
            'accepted_at' => $this->accepted_at?->toIso8601String(),
        ];
    }
}
