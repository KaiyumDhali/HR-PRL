<?php

namespace App\Models;

class EmployeeJobResponsibility extends BaseModel
{
    protected $table = 'employee_job_responsibilities';
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
