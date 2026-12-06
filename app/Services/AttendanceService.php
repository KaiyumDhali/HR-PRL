<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Carbon\Carbon;

class AttendanceService
{
    /** Create or update one day, deriving late / worked / overtime minutes from the shift. */
    public function save(Employee $employee, string $date, array $data): Attendance
    {
        $row = Attendance::firstOrNew(['employee_id' => $employee->id, 'date' => $date]);
        $row->fill($data);

        $shift = $employee->shift;
        $late = $worked = $overtime = $early = 0;

        if (in_array($row->status, ['absent', 'leave'], true)) {
            $row->check_in = $row->check_out = null;
        }
        if ($row->check_in && $shift) {
            $diff = $this->minutes($row->check_in) - $this->minutes($shift->start_time);
            $late = $diff > $shift->grace_minutes && ! $row->late_excused ? $diff : 0;
        }
        if ($row->check_in && $row->check_out) {
            // A check-out earlier than check-in means the shift crossed midnight.
            $worked = ($this->minutes($row->check_out) - $this->minutes($row->check_in) + 1440) % 1440;
            if ($shift) {
                $worked = max(0, $worked - min($shift->break_minutes, $worked));
                $overnight = $this->minutes($shift->end_time) < $this->minutes($shift->start_time);
                if (! $overnight && ! $row->early_excused && $this->minutes($row->check_out) < $this->minutes($shift->end_time)) {
                    $early = $this->minutes($shift->end_time) - $this->minutes($row->check_out);
                }
                $length = ($this->minutes($shift->end_time) - $this->minutes($shift->start_time) + 1440) % 1440;
                $overtime = max(0, $worked - max(0, $length - $shift->break_minutes));
                $overtime = $overtime >= 30 ? $overtime : 0;
            }
        }
        if (in_array($row->status, [null, 'present', 'late'], true)) {
            $row->status = $late > 0 ? 'late' : 'present';
        }
        $row->left_early_minutes = $early;
        $row->late_minutes = $late;
        $row->work_minutes = $worked;
        $row->overtime_minutes = $overtime;
        $row->save();

        return $row;
    }

    /** Mark every active employee without a record or approved leave as absent on a working day. */
    public function markAbsentees(string $date): int
    {
        abort_if($date > Carbon::today()->toDateString(), 422, 'Cannot mark absentees for a future date.');
        abort_if(WorkCalendar::workingDates($date, $date) === [], 422, 'That date is a weekend or holiday.');

        $employees = Employee::where('status', 'active')->where('join_date', '<=', $date)
            ->whereNotIn('id', Attendance::where('date', $date)->select('employee_id'))
            ->whereNotIn('id', LeaveRequest::where('status', 'approved')
                ->where('from_date', '<=', $date)->where('to_date', '>=', $date)->select('employee_id'))
            ->get();

        foreach ($employees as $employee) {
            Attendance::create(['employee_id' => $employee->id, 'date' => $date, 'status' => 'absent']);
        }

        return $employees->count();
    }

    /** Apply an approved delay-in / early-out / out-of-office request to the day's record. */
    public function applyRequest(\App\Models\AttendanceRequest $r): void
    {
        $flags = match ($r->type) {
            'delay_in' => ['late_excused' => true],
            'early_out' => ['early_excused' => true],
            default => ['late_excused' => true, 'early_excused' => true],
        };
        $row = Attendance::where('employee_id', $r->employee_id)->where('date', $r->date)->first();
        $data = $flags + ($r->type === 'out_of_office' ? ['status' => 'present', 'note' => 'Out of office'] : []);
        if ($row && $row->status === 'absent' && $r->type === 'out_of_office') {
            $data['status'] = 'present';
        }
        if (! $row) {
            $data += ['status' => 'present'];
        }
        $this->save($r->employee()->with('shift')->first(), $r->date, $data);
    }

    private function minutes(string $time): int
    {
        [$h, $m] = explode(':', $time);

        return (int) $h * 60 + (int) $m;
    }
}
