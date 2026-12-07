<?php

namespace App\Models;

class LiftJob extends BaseModel
{
    protected $casts = ['is_billable' => 'boolean', 'service_charge' => 'float', 'parts_total' => 'float'];

    public function unit()
    {
        return $this->belongsTo(LiftUnit::class, 'lift_unit_id');
    }

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function parts()
    {
        return $this->hasMany(LiftJobPart::class);
    }

    public function bill()
    {
        return $this->belongsTo(LiftBill::class);
    }
}
