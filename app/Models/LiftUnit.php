<?php

namespace App\Models;

class LiftUnit extends BaseModel
{
    protected $casts = ['is_active' => 'boolean'];

    public function party()
    {
        return $this->belongsTo(Party::class);
    }
}
