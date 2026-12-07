<?php

namespace App\Models;

class VoucherLine extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['debit' => 'float', 'credit' => 'float'];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function voucher()
    {
        return $this->belongsTo(Voucher::class);
    }
}
