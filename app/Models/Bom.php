<?php

namespace App\Models;

class Bom extends BaseModel
{
    protected $casts = ['quantity' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function lines()
    {
        return $this->hasMany(BomLine::class);
    }
}
