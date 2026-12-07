<?php

namespace App\Models;

class Voucher extends BaseModel
{
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function lines()
    {
        return $this->hasMany(VoucherLine::class);
    }
}
