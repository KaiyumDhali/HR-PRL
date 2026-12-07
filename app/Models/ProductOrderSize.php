<?php

namespace App\Models;

class ProductOrderSize extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['quantity' => 'float', 'unit_price' => 'float', 'total_price' => 'float'];

    public function size()
    {
        return $this->belongsTo(ProductAttribute::class, 'size_id');
    }
}
