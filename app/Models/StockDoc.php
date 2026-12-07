<?php

namespace App\Models;

class StockDoc extends BaseModel
{
    public function lines()
    {
        return $this->hasMany(StockDocLine::class);
    }

    public function from()
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function to()
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }
}
