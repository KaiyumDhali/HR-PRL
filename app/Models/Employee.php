<?php

namespace App\Models;

class Employee extends BaseModel
{
    protected $casts = ['basic_salary' => 'float', 'house_rent' => 'float', 'medical_allowance' => 'float', 'transport_allowance' => 'float', 'other_allowance' => 'float', 'pf_percent' => 'float', 'tax_enabled' => 'boolean'];

    public const SENSITIVE = [
        'basic_salary', 'house_rent', 'medical_allowance', 'transport_allowance', 'other_allowance', 'pf_percent',
        'tax_enabled', 'nid', 'bank_name', 'bank_account', 'date_of_birth', 'address',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function designation()
    {
        return $this->belongsTo(Designation::class);
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }

    public function manager()
    {
        return $this->belongsTo(Employee::class, 'manager_id');
    }

    public function grossSalary(): float
    {
        return $this->basic_salary + $this->house_rent + $this->medical_allowance
            + $this->transport_allowance + $this->other_allowance;
    }
}
