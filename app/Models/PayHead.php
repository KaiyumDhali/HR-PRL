<?php

namespace App\Models;

class PayHead extends BaseModel
{
    protected $casts = ['requires_full_attendance' => 'boolean', 'is_active' => 'boolean'];
}
