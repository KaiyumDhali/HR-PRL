<?php

namespace App\Models;

class StockMove extends BaseModel
{
    protected $casts = ['qty' => 'float', 'value' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
