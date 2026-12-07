<?php

namespace App\Models;

class ProductOrderItem extends BaseModel
{
    public $timestamps = false;

    public function sizes()
    {
        return $this->hasMany(ProductOrderSize::class);
    }

    public function order()
    {
        return $this->belongsTo(ProductOrder::class, 'product_order_id');
    }
}
