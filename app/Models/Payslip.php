<?php

namespace App\Models;

class Payslip extends BaseModel
{
    protected $casts = ['basic' => 'float', 'allowances' => 'float', 'overtime' => 'float', 'bonus' => 'float', 'reimbursement' => 'float', 'gross' => 'float', 'absence_deduction' => 'float', 'tax' => 'float', 'provident_fund' => 'float', 'employer_pf' => 'float', 'loan_deduction' => 'float', 'other_deduction' => 'float', 'total_deductions' => 'float', 'net' => 'float', 'unpaid_days' => 'float', 'breakdown' => 'array'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function payrollRun()
    {
        return $this->belongsTo(PayrollRun::class);
    }
}
