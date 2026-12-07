<?php

namespace App\Models;

class Account extends BaseModel
{
    protected $casts = ['is_active' => 'boolean'];

    public function group()
    {
        return $this->belongsTo(AccountGroup::class);
    }

    public function lines()
    {
        return $this->hasMany(VoucherLine::class);
    }
}
