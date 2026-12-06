<?php

namespace App\Models;

class EmployeeJobHistory extends BaseModel
{
    protected $table = 'employee_job_histories';
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
