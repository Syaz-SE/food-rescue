<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Delivery extends Model
{
    use HasFactory;

    protected $table = 'deliveries';

    protected $fillable = [
        'request_id',
        'volunteer_id',
        'status',
<<<<<<< Updated upstream
=======
        'assigned_by',
        'assigned_at',
        'acceptance_deadline_at',
        'accepted_at',
        'picked_up_at',
        'delivered_at',
        'declined_at',
        'decline_reason',
        'pickup_address',
        'pickup_latitude',
        'pickup_longitude',
        'delivery_address',
        'delivery_latitude',
        'delivery_longitude',
    ];

    protected $casts = [
        'assigned_at' => 'datetime',
        'acceptance_deadline_at' => 'datetime',
        'accepted_at' => 'datetime',
        'picked_up_at' => 'datetime',
        'delivered_at' => 'datetime',
        'declined_at' => 'datetime',
        'pickup_latitude' => 'decimal:6',
        'pickup_longitude' => 'decimal:6',
        'delivery_latitude' => 'decimal:6',
        'delivery_longitude' => 'decimal:6',
>>>>>>> Stashed changes
    ];

    public function request()
    {
        return $this->belongsTo(FoodRequest::class, 'request_id');
    }

    public function volunteer()
    {
        return $this->belongsTo(User::class, 'volunteer_id');
    }
}
