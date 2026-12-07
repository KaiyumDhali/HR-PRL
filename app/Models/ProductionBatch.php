<?php

namespace App\Models;

class ProductionBatch extends BaseModel
{
    protected $casts = ['planned_qty' => 'float', 'produced_qty' => 'float', 'extra_cost' => 'float', 'total_cost' => 'float'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function bom()
    {
        return $this->belongsTo(Bom::class);
    }

    public function productOrder()
    {
        return $this->belongsTo(ProductOrder::class);
    }

    public function lines()
    {
        return $this->hasMany(ProductionBatchLine::class);
    }
}
