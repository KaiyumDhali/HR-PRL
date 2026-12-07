<?php

namespace App\Models;

class LiftContract extends BaseModel
{
    public const CYCLE_MONTHS = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'yearly' => 12];

    protected $casts = ['fee_per_cycle' => 'float'];

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function units()
    {
        return $this->belongsToMany(LiftUnit::class, 'lift_contract_unit');
    }

    public function jobs()
    {
        return $this->hasMany(LiftJob::class, 'contract_id');
    }

    public function bills()
    {
        return $this->hasMany(LiftBill::class, 'contract_id');
    }
}
