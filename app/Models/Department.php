<?php

namespace App\Models;

class Department extends BaseModel
{
    public function employees()
    {
        return $this->hasMany(Employee::class);
    }
}
