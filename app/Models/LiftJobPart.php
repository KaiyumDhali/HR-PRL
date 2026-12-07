<?php

namespace App\Models;

class LiftJobPart extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['quantity' => 'float', 'unit_price' => 'float', 'cost' => 'float', 'total_amount' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
