<?php

namespace App\Models;

class DailyProduction extends BaseModel
{
    protected $casts = ['quantity' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
