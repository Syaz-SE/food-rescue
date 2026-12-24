<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BeneficiaryFeedback extends Model
{
    use HasFactory;

    public const STATUSES = ['open', 'reviewed', 'resolved'];

    protected $table = 'beneficiary_feedback';

    protected $fillable = [
        'beneficiary_id',
        'request_id',
        'subject',
        'message',
        'status',
        'admin_response',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function beneficiary()
    {
        return $this->belongsTo(User::class, 'beneficiary_id');
    }

    public function request()
    {
        return $this->belongsTo(FoodRequest::class, 'request_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
