<?php

namespace App\Models;

class PayrollRun extends BaseModel
{
    protected $casts = ['total_gross' => 'float', 'total_deductions' => 'float', 'total_net' => 'float'];

    public function payslips()
    {
        return $this->hasMany(Payslip::class);
    }
}
