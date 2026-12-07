<?php

namespace App\Models;

class Invoice extends BaseModel
{
    protected $casts = ['subtotal' => 'float', 'discount' => 'float', 'vat' => 'float', 'vat_rate' => 'float', 'total' => 'float', 'paid' => 'float'];

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function lines()
    {
        return $this->hasMany(InvoiceLine::class);
    }
}
