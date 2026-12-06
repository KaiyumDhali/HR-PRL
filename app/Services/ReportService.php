<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\LeaveRequest;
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

    /** One row per active employee for a day: present, late, absent, on leave, or off. */
    public function daily(string $date, ?array $ids): array
    {
        $off = WorkCalendar::workingDates($date, $date) === [];
        $records = Attendance::where('date', $date)->get()->keyBy('employee_id');
        $onLeave = LeaveRequest::where('status', 'approved')->where('from_date', '<=', $date)->where('to_date', '>=', $date)->pluck('employee_id')->flip();

        $rows = Employee::with(['department:id,name', 'branch:id,name', 'section:id,name'])->where('status', 'active')->where('join_date', '<=', $date)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('code')->get()->map(function ($e) use ($records, $onLeave, $off) {
                $r = $records->get($e->id);
                $status = $r ? $r->status : ($onLeave->has($e->id) ? 'leave' : ($off ? 'off' : 'absent'));

                return ['employee_id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'department' => $e->department?->name, 'branch' => $e->branch?->name,
                    'section' => $e->section?->name, 'status' => $status, 'check_in' => $r?->check_in, 'check_out' => $r?->check_out, 'late_minutes' => $r?->late_minutes ?? 0];
            })->values()->all();

        return ['date' => $date, 'off_day' => $off, 'totals' => collect($rows)->countBy('status')->all(), 'rows' => $rows];
    }

    /** Month grid: P present, L late, A absent, H half day, V leave, W weekend/holiday, - no data yet. */
    public function timeCard(string $month, ?array $ids): array
    {
        $from = "$month-01";
        $to = date('Y-m-t', strtotime($from));
        $today = now()->toDateString();
        $working = array_flip(WorkCalendar::workingDates($from, $to));
        $att = Attendance::whereBetween('date', [$from, $to])->get()->groupBy('employee_id');
        $leaves = LeaveRequest::where('status', 'approved')->where('from_date', '<=', $to)->where('to_date', '>=', $from)->get()->groupBy('employee_id');
        $code = ['present' => 'P', 'late' => 'L', 'absent' => 'A', 'half_day' => 'H', 'leave' => 'V'];
        $days = (int) date('t', strtotime($from));

        $rows = Employee::where('status', 'active')->where('join_date', '<=', $to)->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('code')->get()->map(function ($e) use ($att, $leaves, $working, $code, $days, $month, $today) {
                $byDate = $att->get($e->id, collect())->keyBy('date');
                $cells = [];
                for ($d = 1; $d <= $days; $d++) {
                    $date = sprintf('%s-%02d', $month, $d);
                    $onLeave = $leaves->get($e->id, collect())->contains(fn ($l) => $l->from_date <= $date && $l->to_date >= $date);
                    $cells[] = isset($byDate[$date]) ? ($code[$byDate[$date]->status] ?? '?')
                        : (! isset($working[$date]) ? 'W' : ($onLeave ? 'V' : ($date > $today || $date < $e->join_date ? '-' : 'A')));
                }
                $c = array_count_values($cells);

                return ['code' => $e->code, 'name' => $e->name, 'cells' => $cells, 'present' => ($c['P'] ?? 0) + ($c['L'] ?? 0), 'late' => $c['L'] ?? 0,
                    'absent' => $c['A'] ?? 0, 'leave' => $c['V'] ?? 0];
            })->values()->all();

        return ['days' => $days, 'rows' => $rows];
    }

    /** Leave taken and remaining per employee and leave type for a year. */
    public function leave(int $year, ?array $ids): array
    {
        $service = app(LeaveService::class);

        return Employee::where('status', 'active')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('code')->get()->map(function ($e) use ($service, $year) {
            $row = ['code' => $e->code, 'name' => $e->name];
            foreach ($service->balances($e->id, $year) as $b) {
                $row[$b['name']] = "{$b['used']} / {$b['entitled']}";
            }

            return $row;
        })->all();
    }
}
