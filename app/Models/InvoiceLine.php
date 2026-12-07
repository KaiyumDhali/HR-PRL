<?php

namespace App\Models;

class InvoiceLine extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['qty' => 'float', 'rate' => 'float', 'gross' => 'float', 'net' => 'float', 'vat' => 'float', 'cost' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
