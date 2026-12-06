<?php

namespace App\Models;

class Meeting extends BaseModel
{
    protected $casts = ['department_ids' => 'array', 'employee_ids' => 'array'];
}
