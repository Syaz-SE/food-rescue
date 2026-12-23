<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PhoneChangeOtp extends Model
{
    protected $fillable = [
        'user_id',
        'new_phone',
        'code_hash',
        'attempts',
        'expires_at',
        'verified_at',
    ];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'attempts' => 'integer',
        'expires_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
