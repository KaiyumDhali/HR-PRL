<?php

namespace App\Models;

class JobOpening extends BaseModel
{
    public function department()
    {
        return $this->belongsTo(Department::class);
    }
}
