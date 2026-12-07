<?php

namespace App\Models;

class ProductOrder extends BaseModel
{
    protected $casts = ['total_qty' => 'float', 'total_amount' => 'float'];

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function items()
    {
        return $this->hasMany(ProductOrderItem::class);
    }
}
