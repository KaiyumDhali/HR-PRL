<?php

namespace App\Models;

class Document extends BaseModel
{
    protected $hidden = ['path'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
