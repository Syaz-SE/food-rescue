<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\SoftDeletes;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'full_name',
        'email',
        'password',
        'phone',
        'address',
        'role',
        'is_deleted',
        'terms_accepted_at',
        'terms_version',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_deleted' => 'boolean',
        'terms_accepted_at' => 'datetime',
    ];

    public function foods()
    {
        return $this->hasMany(Food::class);
    }

    public function donorOrganization()
    {
        return $this->hasOne(DonorOrganization::class);
    }

    public function beneficiary()
    {
        return $this->hasOne(Beneficiary::class);
    }

    public function volunteer()
    {
        return $this->hasOne(Volunteer::class);
    }

    public function requests()
    {
        return $this->hasMany(FoodRequest::class, 'beneficiary_id');
    }

    public function deliveries()
    {
        return $this->hasMany(Delivery::class, 'volunteer_id');
    }

    public function termsAcceptances()
    {
        return $this->hasMany(TermsAcceptance::class, 'user_id');
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }
}
