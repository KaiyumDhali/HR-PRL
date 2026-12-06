<?php

namespace App\Services;

use App\Models\Employee;

class FormulaVars
{
    public const NAMES = ['Basic Salary', 'Gross'];

    public static function for(Employee $e): array
    {
        return ['Basic Salary' => (float) $e->basic_salary, 'Gross' => $e->grossSalary()];
    }

    /** Sample values used to check a formula when it is saved. */
    public static function sample(): array
    {
        return ['Basic Salary' => 10000, 'Gross' => 20000];
    }
}
