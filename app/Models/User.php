<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    public const ROLES = ['admin', 'hr', 'manager', 'accountant', 'employee'];

    protected $fillable = ['name', 'email', 'password', 'role', 'is_active'];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = ['password' => 'hashed', 'is_active' => 'boolean'];

    public function employee()
    {
        return $this->hasOne(Employee::class);
    }

    public function isHr(): bool
    {
        return in_array($this->role, ['admin', 'hr'], true);
    }

    public function employeeId(): ?int
    {
        return $this->employee?->id;
    }

    /** Employee ids this user may see. null means everyone. */
    public function visibleEmployeeIds(): ?array
    {
        if ($this->isHr()) {
            return null;
        }
        $own = $this->employeeId();
        if (! $own) {
            return [];
        }

        return $this->role === 'manager'
            ? Employee::where('manager_id', $own)->pluck('id')->push($own)->all()
            : [$own];
    }

    /** May approve things for this employee (never for oneself, except admin). */
    public function canDecideFor(int $employeeId): bool
    {
        if ($this->role === 'admin') {
            return true;
        }
        if ($employeeId === $this->employeeId()) {
            return false;
        }

        return $this->role === 'hr'
            || ($this->role === 'manager' && Employee::whereKey($employeeId)->where('manager_id', $this->employeeId())->exists());
    }
}
