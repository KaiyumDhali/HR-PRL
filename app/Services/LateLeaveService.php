<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\LateLeaveDeduction;
use App\Models\LeaveType;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/** Converts monthly late arrivals into leave or salary deductions according to the late policy. */
class LateLeaveService
{
    public function __construct(private LeaveService $leaves, private OvertimeService $overtime) {}

    public function report(string $month, ?array $employeeIds = null): array
    {
        $p = Settings::get('late_policy');
        $from = "$month-01";
        $to = date('Y-m-t', strtotime($from));
        $working = array_flip(WorkCalendar::workingDates($from, $to));
        $year = (int) substr($month, 0, 4);
        $applied = LateLeaveDeduction::with('leaveType')->where('month', $month)->get()->groupBy('employee_id');
        $perDays = Employee::whereIn('id', $employeeIds ?? Employee::pluck('id'))->get()->keyBy('id');

        $days = Attendance::whereBetween('date', [$from, $to])
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))->get()->groupBy('employee_id');

        $out = [];
        foreach (Employee::where('status', 'active')->when($employeeIds !== null, fn ($q) => $q->whereIn('id', $employeeIds))->orderBy('code')->get() as $e) {
            $late = $early = $both = 0;
            foreach ($days->get($e->id, collect()) as $a) {
                if (! isset($working[$a->date])) {
                    continue;
                }
                $isLate = $a->late_minutes > 0 && ! $a->late_excused;
                $isEarly = $p['count_early_out'] && $a->left_early_minutes > 0 && ! $a->early_excused;
                $late += $isLate ? 1 : 0;
                $early += $isEarly ? 1 : 0;
                $both += ($isLate || $isEarly) ? 1 : 0;
            }
            $need = $this->daysFor($p, $both);
            $balances = collect($this->leaves->balances($e->id, $year, $month))->keyBy('name');
            $out[] = [
                'employee_id' => $e->id, 'code' => $e->code, 'name' => $e->name,
                'late_days' => $late, 'early_days' => $early, 'counted_days' => $both, 'days_to_deduct' => $need,
                'balances' => $balances->map(fn ($b) => max(0, $b['remaining']))->all(),
                'suggestion' => $this->plan($p['order'], $need, $balances),
                'applied' => ($applied->get($e->id) ?? collect())->map(fn ($d) => ['type' => $d->kind === 'salary' ? 'Salary' : $d->leaveType?->name, 'days' => $d->days])->values()->all(),
            ];
        }

        return $out;
    }

    public function daysFor(array $p, int $count): int
    {
        if ($p['late_count'] < 1 || $count < $p['late_count']) {
            return 0;
        }

        return ($p['repeat'] ? intdiv($count, $p['late_count']) : 1) * $p['deduct_days'];
    }

    private function plan(array $order, int $need, $balances): array
    {
        $plan = [];
        foreach ($order as $type) {
            if ($need < 1) {
                break;
            }
            $take = $type === 'Salary' ? $need : min($need, (int) floor($balances[$type]['remaining'] ?? 0));
            if ($take > 0) {
                $plan[] = ['type' => $type, 'days' => $take];
                $need -= $take;
            }
        }

        return $plan;
    }

    /** Save the deductions for one employee and month (replaces earlier ones). */
    public function apply(string $month, int $employeeId, array $deductions, int $userId): void
    {
        $this->overtime->assertOpen($month);
        $year = (int) substr($month, 0, 4);
        $row = collect($this->report($month, [$employeeId]))->first();
        abort_unless($row, 404);
        $balances = collect($this->leaves->balances($employeeId, $year, $month))->keyBy('name');

        DB::transaction(function () use ($month, $employeeId, $deductions, $userId, $balances, $row) {
            LateLeaveDeduction::where('employee_id', $employeeId)->where('month', $month)->delete();
            foreach ($deductions as $d) {
                if ($d['days'] < 1) {
                    continue;
                }
                if ($d['type'] === 'Salary') {
                    $leaveTypeId = null;
                } else {
                    $type = LeaveType::where('name', $d['type'])->first();
                    abort_unless($type, 422, "Unknown leave type {$d['type']}.");
                    abort_if($d['days'] > ($balances[$type->name]['remaining'] ?? 0), 422, "Not enough {$type->name} balance.");
                    $leaveTypeId = $type->id;
                }
                LateLeaveDeduction::create([
                    'employee_id' => $employeeId, 'month' => $month, 'kind' => $leaveTypeId ? 'leave' : 'salary', 'leave_type_id' => $leaveTypeId,
                    'days' => $d['days'], 'late_count' => $row['counted_days'], 'applied_by' => $userId,
                ]);
            }
        });
        Audit::log('late-leave.apply', "employee #$employeeId $month");
    }

    /** Apply the suggested plan to everyone who needs a deduction and has none yet. */
    public function applyAll(string $month, int $userId): int
    {
        $count = 0;
        foreach ($this->report($month) as $row) {
            if ($row['days_to_deduct'] > 0 && ! $row['applied']) {
                $this->apply($month, $row['employee_id'], $row['suggestion'], $userId);
                $count++;
            }
        }

        return $count;
    }
}
