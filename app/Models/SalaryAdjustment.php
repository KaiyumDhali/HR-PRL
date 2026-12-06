<?php

namespace App\Models;

class SalaryAdjustment extends BaseModel
{
    protected $casts = ['amount' => 'float'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
