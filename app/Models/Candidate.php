<?php

namespace App\Models;

class Candidate extends BaseModel
{
    public function jobOpening()
    {
        return $this->belongsTo(JobOpening::class);
    }
}
