<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Volunteer extends Model
{
    protected $primaryKey = 'volunteer_id';

    protected $fillable = [
<<<<<<< Updated upstream
        'vehicle_type', 'has_refrigeration', 'license_number', 'phone_number', 'availability_status',
=======
        'full_name',
        'vehicle_type',
        'vehicle_capacity',
        'has_refrigeration',
        'license_number',
        'phone_number',
        'address',
        'latitude',
        'longitude',
        'availability_status',
>>>>>>> Stashed changes
    ];

    protected $casts = [
        'vehicle_capacity' => 'integer',
        'has_refrigeration' => 'boolean',
        'rating_avg' => 'decimal:2',
    ];
}
