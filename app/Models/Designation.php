<?php

namespace App\Models;

class Designation extends BaseModel
{
    public function department()
    {
        return $this->belongsTo(Department::class);
    }
}
