<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MatchingRecommendation extends Model
{
    protected $table = 'matching_recommendations';

    protected $fillable = [
        'food_id',
        'request_id',
        'beneficiary_id',
        'suggested_volunteer_id',
        'score',
        'rank',
        'is_top_candidate',
        'is_only_candidate',
        'reasons',
        'status',
        'decision_reason',
        'decided_by',
        'decided_at',
    ];

    protected $casts = [
        'score' => 'decimal:2',
        'rank' => 'integer',
        'is_top_candidate' => 'boolean',
        'is_only_candidate' => 'boolean',
        'reasons' => 'array',
        'decided_at' => 'datetime',
    ];

    public function food()
    {
        return $this->belongsTo(Food::class, 'food_id');
    }

    public function request()
    {
        return $this->belongsTo(FoodRequest::class, 'request_id');
    }

    public function beneficiary()
    {
        return $this->belongsTo(User::class, 'beneficiary_id');
    }

    public function suggestedVolunteer()
    {
        return $this->belongsTo(User::class, 'suggested_volunteer_id');
    }
}
