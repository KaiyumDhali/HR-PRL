<?php

namespace App\Models;

class Termination extends BaseModel
{
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
