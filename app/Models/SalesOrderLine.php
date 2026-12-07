<?php

namespace App\Models;

class SalesOrderLine extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['qty' => 'float', 'rate' => 'float', 'discount' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
