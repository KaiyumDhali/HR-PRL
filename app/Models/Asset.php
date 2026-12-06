<?php

namespace App\Models;

class Asset extends BaseModel
{
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
