<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DualConfirmationConflictLog extends Model
{
    protected $table = 'dual_confirmation_conflict_logs';
    public $timestamps = false;

    protected $fillable = [
        'request_id',
        'conflict_type',
        'previous_status',
        'resolved_status',
        'reason',
        'admin_id',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function request()
    {
        return $this->belongsTo(FoodRequest::class, 'request_id');
    }

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
