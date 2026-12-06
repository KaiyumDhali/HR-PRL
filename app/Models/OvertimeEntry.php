<?php

namespace App\Models;

class OvertimeEntry extends BaseModel
{
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
