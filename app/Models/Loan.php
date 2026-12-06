<?php

namespace App\Models;

class Loan extends BaseModel
{
    protected $casts = ['amount' => 'float', 'installment' => 'float', 'paid' => 'float'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
