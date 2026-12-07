<?php

namespace App\Models;

class BomLine extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['quantity' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
