<?php

namespace App\Models;

class Resignation extends BaseModel
{
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
