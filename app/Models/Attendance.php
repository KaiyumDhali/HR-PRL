<?php

namespace App\Models;

class Attendance extends BaseModel
{
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
