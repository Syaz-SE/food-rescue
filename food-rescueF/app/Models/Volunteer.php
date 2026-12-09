<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Volunteer extends Model
{
    protected $primaryKey = 'volunteer_id';

    protected $fillable = [
        'vehicle_type', 'has_refrigeration', 'license_number', 'phone_number', 'availability_status',
    ];

    protected $casts = [
        'has_refrigeration' => 'boolean',
        'rating_avg' => 'decimal:2',
    ];
}
