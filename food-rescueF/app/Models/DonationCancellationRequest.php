<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DonationCancellationRequest extends Model
{
    public const STATUSES = ['pending', 'approved_all', 'approved_available_only', 'rejected'];

    protected $table = 'donation_cancellation_requests';

    protected $fillable = [
        'food_id',
        'donor_id',
        'reason',
        'status',
        'admin_decision_reason',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function food()
    {
        return $this->belongsTo(Food::class, 'food_id');
    }

    public function donor()
    {
        return $this->belongsTo(User::class, 'donor_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
