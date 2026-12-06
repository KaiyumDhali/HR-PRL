<?php

namespace App\Models;

class AttendanceRequest extends BaseModel
{
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
