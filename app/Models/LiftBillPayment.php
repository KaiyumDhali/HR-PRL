<?php

namespace App\Models;

class LiftBillPayment extends BaseModel
{
    public function bill()
    {
        return $this->belongsTo(LiftBill::class, 'lift_bill_id');
    }
}
