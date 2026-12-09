<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TermsVersion extends Model
{
    use HasFactory;

    protected $table = 'terms_versions';

    protected $fillable = [
        'version',
        'title',
        'summary',
        'requires_acceptance',
        'published_at',
        'documents',
    ];

    protected $casts = [
        'requires_acceptance' => 'boolean',
        'published_at' => 'datetime',
        'documents' => 'array',
    ];

    public function scopePublished($query)
    {
        return $query->where('published_at', '<=', now());
    }
}
