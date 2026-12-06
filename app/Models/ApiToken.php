<?php

namespace App\Models;

class ApiToken extends BaseModel
{
    protected $casts = ['expires_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
