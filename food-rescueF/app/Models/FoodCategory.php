<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FoodCategory extends Model
{
    protected $primaryKey = 'category_id';

    public function foods()
    {
        return $this->hasMany(Food::class, 'category_id');
    }
}
