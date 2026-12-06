<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\PayrollRun;
use App\Support\Settings;

class OvertimeService
{
    public function isLocked(string $month): bool
    {
        return PayrollRun::where('month', $month)->where('status', '!=', 'draft')->exists();
    }

    public function assertOpen(string $month): void
    {
        abort_if($this->isLocked($month), 422, "Payroll for $month is already approved. Overtime cannot be changed.");
    }

    /** Build overtime rows from attendance. Approved, rejected and manual rows are never overwritten. */
    public function generate(string $month, ?int $employeeId = null): array
    {
        $s = Settings::get('overtime');
        abort_if($s['mode'] === 'manual', 422, 'Overtime mode is "manual only". Change it in Settings to generate from attendance.');
        $this->assertOpen($month);

        $from = "$month-01";
        $to = date('Y-m-t', strtotime($from));
        $weekend = Settings::get('weekend_days');
        $holidays = WorkCalendar::holidayDates($from, $to);
        $status = $s['mode'] === 'auto_approve' ? 'approved' : 'draft';
        $result = ['employees' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'removed' => 0];

        $employees = Employee::with('shift')->where('status', 'active')->where('overtime_enabled', true)
            ->when($employeeId, fn ($q) => $q->whereKey($employeeId))->get();

        foreach ($employees as $e) {
            $result['employees']++;
            $officeEnd = $e->shift?->end_time ?: '17:00';
            $keep = [];
            $rows = Attendance::where('employee_id', $e->id)->whereBetween('date', [$from, $to])
                ->whereNotNull('check_in')->whereNotNull('check_out')->get();

            foreach ($rows as $a) {
                $off = isset($holidays[$a->date]) || in_array(\Carbon\Carbon::parse($a->date)->dayOfWeek, $weekend);
                if ($off) {
                    if (! $s['count_holiday_work']) {
                        continue;
                    }
                    $minutes = $a->work_minutes;
                    $cap = $s['holiday_max_hours'] * 60;
                } else {
                    $out = $this->min($a->check_out);
                    $in = $this->min($a->check_in);
                    if ($out < $in) {
                        $out += 1440;
                    }
                    $minutes = $out - $this->min($officeEnd);
                    $cap = $s['max_hours_per_day'] * 60;
                }
                if ($minutes < $s['min_minutes'] || $minutes <= 0) {
                    continue;
                }
                $minutes = (int) (floor(min($minutes, $cap) / max(1, $s['round_minutes'])) * max(1, $s['round_minutes']));
                if ($minutes <= 0) {
                    continue;
                }
                $keep[] = $a->date;
                $entry = OvertimeEntry::where(['employee_id' => $e->id, 'date' => $a->date, 'source' => 'auto'])->first();
                if (! $entry) {
                    OvertimeEntry::create(['employee_id' => $e->id, 'month' => $month, 'date' => $a->date, 'minutes' => $minutes, 'source' => 'auto', 'status' => $status]);
                    $result['created']++;
                } elseif ($entry->status === 'draft' && $entry->minutes !== $minutes) {
                    $entry->update(['minutes' => $minutes]);
                    $result['updated']++;
                } else {
                    $result['skipped']++;
                }
            }
            $result['removed'] += OvertimeEntry::where(['employee_id' => $e->id, 'month' => $month, 'source' => 'auto', 'status' => 'draft'])
                ->whereNotIn('date', $keep)->delete();
        }

        return $result;
    }

    public function approvedMinutes(int $employeeId, string $month): int
    {
        return (int) OvertimeEntry::where('employee_id', $employeeId)->where('month', $month)->where('status', 'approved')->sum('minutes');
    }

    private function min(string $t): int
    {
        [$h, $m] = explode(':', $t);

        return (int) $h * 60 + (int) $m;
    }
}
