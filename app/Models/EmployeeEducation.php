<?php

namespace App\Models;

class EmployeeEducation extends BaseModel
{
    protected $table = 'employee_educations';
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
