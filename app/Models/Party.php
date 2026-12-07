<?php

namespace App\Models;

class Party extends BaseModel
{
    protected $casts = ['is_active' => 'boolean', 'discount_rate' => 'float', 'credit_limit' => 'float'];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function customerType()
    {
        return $this->belongsTo(CustomerType::class);
    }
}
