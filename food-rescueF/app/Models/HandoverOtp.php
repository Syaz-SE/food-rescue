<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HandoverOtp extends Model
{
    protected $table = 'handover_otps';

    protected $fillable = [
        'request_id',
        'stage',
        'recipient_role',
        'recipient_user_id',
        'code_hash',
        'code_encrypted',
        'attempts',
        'expires_at',
        'verified_at',
        'verified_by',
    ];

    protected $hidden = [
        'code_hash',
        'code_encrypted',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'expires_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    public function request()
    {
        return $this->belongsTo(FoodRequest::class, 'request_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }
}
