<?php

namespace App\Models;

class Employee extends BaseModel
{
    protected $casts = ['basic_salary' => 'float', 'house_rent' => 'float', 'medical_allowance' => 'float', 'transport_allowance' => 'float', 'other_allowance' => 'float', 'pf_percent' => 'float', 'tax_enabled' => 'boolean'];

    public const SENSITIVE = [
        'basic_salary', 'house_rent', 'medical_allowance', 'transport_allowance', 'other_allowance', 'pf_percent',
        'tax_enabled', 'salary_held_up', 'overtime_enabled', 'father_name', 'mother_name', 'blood_group', 'marital_status',
        'spouse_name', 'religion', 'emergency_contact_name', 'emergency_contact_phone', 'highest_education', 'permanent_address', 'nid', 'bank_name', 'bank_account', 'date_of_birth', 'address',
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

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function section()
    {
        return $this->belongsTo(Section::class);
    }

    public function line()
    {
        return $this->belongsTo(Line::class);
    }

    public function grade()
    {
        return $this->belongsTo(Grade::class);
    }

    public function employeeType()
    {
        return $this->belongsTo(EmployeeType::class);
    }

    public function salarySection()
    {
        return $this->belongsTo(SalarySection::class);
    }

    public function grossSalary(): float
    {
        return $this->basic_salary + $this->house_rent + $this->medical_allowance
            + $this->transport_allowance + $this->other_allowance;
    }

    /** Record that the employee leaves on $date; the account is closed once that date has passed. */
    public function separate(string $date, string $type): void
    {
        $this->update(['exit_date' => $date, 'quit_type' => $type]);
        $this->closeIfGone();
    }

    public function closeIfGone(): void
    {
        if ($this->exit_date && $this->exit_date <= now()->toDateString() && $this->status !== 'terminated') {
            $this->update(['status' => 'terminated']);
            if ($this->user && $this->user->role !== 'admin') {
                $this->user->update(['is_active' => false]);
                ApiToken::where('user_id', $this->user_id)->delete();
            }
        }
    }
}
