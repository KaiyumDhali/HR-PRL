<?php

namespace App\Models;

class EmployeePayHead extends BaseModel
{
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function payHead()
    {
        return $this->belongsTo(PayHead::class);
    }
}
