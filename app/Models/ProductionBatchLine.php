<?php

namespace App\Models;

class ProductionBatchLine extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['qty' => 'float', 'used_qty' => 'float', 'cost' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
