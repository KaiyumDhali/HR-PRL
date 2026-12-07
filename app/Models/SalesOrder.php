<?php

namespace App\Models;

class SalesOrder extends BaseModel
{
    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function lines()
    {
        return $this->hasMany(SalesOrderLine::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
}
