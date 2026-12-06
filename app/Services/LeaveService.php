<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

class LeaveService
{
    public function balances(int $employeeId, int $year): array
    {
        $used = LeaveRequest::where('employee_id', $employeeId)
            ->whereIn('status', ['approved', 'pending'])
            ->whereBetween('from_date', ["$year-01-01", "$year-12-31"])
            ->get()->groupBy('leave_type_id');

        return LeaveType::orderBy('name')->get()->map(function (LeaveType $type) use ($used) {
            $rows = $used->get($type->id, collect());
            $approved = (int) $rows->where('status', 'approved')->sum('days');
            $pending = (int) $rows->where('status', 'pending')->sum('days');

            return [
                'leave_type_id' => $type->id, 'name' => $type->name, 'is_paid' => $type->is_paid,
                'entitled' => $type->days_per_year, 'used' => $approved, 'pending' => $pending,
                'remaining' => $type->days_per_year - $approved - $pending,
            ];
        })->all();
    }

    public function apply(int $employeeId, array $data): LeaveRequest
    {
        return DB::transaction(function () use ($employeeId, $data) {
            $from = $data['from_date'];
            $to = $data['to_date'];
            abort_if(substr($from, 0, 4) !== substr($to, 0, 4), 422, 'Apply separately for each calendar year.');

            $days = count(WorkCalendar::workingDates($from, $to));
            abort_if($days === 0, 422, 'The selected range has no working days.');

            $overlap = LeaveRequest::where('employee_id', $employeeId)->whereIn('status', ['pending', 'approved'])
                ->where('from_date', '<=', $to)->where('to_date', '>=', $from)->exists();
            abort_if($overlap, 422, 'This overlaps with another leave request.');

            $type = LeaveType::findOrFail($data['leave_type_id']);
            if ($type->is_paid) {
                $balance = collect($this->balances($employeeId, (int) substr($from, 0, 4)))
                    ->firstWhere('leave_type_id', $type->id);
                abort_if($days > $balance['remaining'], 422, "Not enough balance. Remaining: {$balance['remaining']} day(s).");
            }

            return LeaveRequest::create([
                'employee_id' => $employeeId, 'leave_type_id' => $type->id, 'from_date' => $from,
                'to_date' => $to, 'days' => $days, 'reason' => $data['reason'] ?? null, 'status' => 'pending',
            ]);
        });
    }

    public function decide(LeaveRequest $leave, User $user, string $status, ?string $note = null): LeaveRequest
    {
        abort_unless($user->canDecideFor($leave->employee_id), 403, 'You cannot decide this request.');
        abort_unless($leave->status === 'pending', 422, 'This request has already been decided.');

        $leave->update(['status' => $status, 'decision_note' => $note, 'decided_by' => $user->id]);
        Audit::log("leave.$status", "leave #{$leave->id}");

        return $leave;
    }
}
