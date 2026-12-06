<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\PayrollRun;

class ReportService
{
    public function attendance(string $month, ?array $employeeIds): array
    {
        $rows = Attendance::where('date', 'like', "$month-%")
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->get()->groupBy('employee_id');

        return Employee::when($employeeIds !== null, fn ($q) => $q->whereIn('id', $employeeIds))
            ->where('status', 'active')->orderBy('code')->get()
            ->map(function ($e) use ($rows) {
                $r = $rows->get($e->id, collect());

                return [
                    'code' => $e->code, 'name' => $e->name,
                    'present' => $r->whereIn('status', ['present', 'late'])->count(),
                    'late' => $r->where('status', 'late')->count(),
                    'half_day' => $r->where('status', 'half_day')->count(),
                    'absent' => $r->where('status', 'absent')->count(),
                    'overtime_hours' => round($r->sum('overtime_minutes') / 60, 1),
                ];
            })->values()->all();
    }

    public function headcount(): array
    {
        return Employee::with('department')->where('status', 'active')->get()
            ->groupBy(fn ($e) => $e->department?->name ?? 'Unassigned')
            ->map(fn ($g, $name) => [
                'department' => $name, 'employees' => $g->count(),
                'monthly_salary' => round($g->sum(fn ($e) => $e->grossSalary()), 2),
            ])->values()->all();
    }

    public function payroll(): array
    {
        return PayrollRun::orderByDesc('month')->limit(12)->get()->reverse()
            ->map->only(['month', 'status', 'employee_count', 'total_gross', 'total_deductions', 'total_net'])->values()->all();
    }
}
