<?php

namespace App\Models;

class LiftBill extends BaseModel
{
    protected $casts = ['service_amount' => 'float', 'parts_amount' => 'float', 'discount' => 'float', 'total_amount' => 'float', 'paid_amount' => 'float'];

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function payments()
    {
        return $this->hasMany(LiftBillPayment::class);
    }

    public function contract()
    {
        return $this->belongsTo(LiftContract::class);
    }
}
