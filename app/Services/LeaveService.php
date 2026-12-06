<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LateLeaveDeduction;
use App\Models\LeaveEntitlement;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

class LeaveService
{
    /** Balances for one year. $exceptLateMonth ignores late-leave already applied for that month (used when re-planning it). */
    public function balances(int $employeeId, int $year, ?string $exceptLateMonth = null): array
    {
        $used = LeaveRequest::where('employee_id', $employeeId)
            ->whereIn('status', ['approved', 'pending'])
            ->whereBetween('from_date', ["$year-01-01", "$year-12-31"])
            ->get()->groupBy('leave_type_id');
        $late = LateLeaveDeduction::where('employee_id', $employeeId)->where('kind', 'leave')->where('month', 'like', "$year-%")
            ->when($exceptLateMonth, fn ($q) => $q->where('month', '!=', $exceptLateMonth))
            ->get()->groupBy('leave_type_id');
        $own = LeaveEntitlement::where('employee_id', $employeeId)->where('year', $year)->pluck('days', 'leave_type_id');

        return LeaveType::orderBy('name')->get()->map(function (LeaveType $type) use ($used, $late, $own) {
            $rows = $used->get($type->id, collect());
            $approved = (int) $rows->where('status', 'approved')->sum('days') + (int) $late->get($type->id, collect())->sum('days');
            $pending = (int) $rows->where('status', 'pending')->sum('days');
            $entitled = (float) ($own[$type->id] ?? $type->days_per_year);

            return [
                'leave_type_id' => $type->id, 'name' => $type->name, 'is_paid' => $type->is_paid,
                'entitled' => $entitled, 'used' => $approved, 'pending' => $pending,
                'remaining' => $entitled - $approved - $pending,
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

            $leave = LeaveRequest::create([
                'employee_id' => $employeeId, 'leave_type_id' => $type->id, 'from_date' => $from,
                'to_date' => $to, 'days' => $days, 'reason' => $data['reason'] ?? null, 'status' => 'pending',
                'approvals' => [],
            ]);
            // Skip the line-manager step for employees who have no manager.
            $flow = $this->flow();
            if ($flow && $flow[0] === 'manager' && ! Employee::whereKey($employeeId)->value('manager_id')) {
                $leave->update(['stage' => 1]);
            }

            return $leave;
        });
    }

    /** @return string[] approval chain; empty means a single approval is enough. */
    public function flow(): array
    {
        return array_values(Settings::get('leave_flow') ?: []);
    }

    /** Role expected to decide the request now (null when any approver may decide). */
    public function waitingFor(LeaveRequest $leave): ?string
    {
        $flow = $this->flow();

        return $leave->status === 'pending' && $flow ? ($flow[$leave->stage] ?? null) : null;
    }

    public function decide(LeaveRequest $leave, User $user, string $status, ?string $note = null): LeaveRequest
    {
        abort_unless($user->canDecideFor($leave->employee_id), 403, 'You cannot decide this request.');
        abort_unless($leave->status === 'pending', 422, 'This request has already been decided.');

        $flow = $this->flow();
        $expected = $flow ? ($flow[$leave->stage] ?? null) : null;
        if ($expected) {
            $allowed = match ($expected) {
                'manager' => in_array($user->role, ['manager', 'hr', 'admin']),
                'hr' => in_array($user->role, ['hr', 'admin']),
                default => $user->role === 'admin',
            };
            abort_unless($allowed, 403, "This request is waiting for the $expected.");
        }

        $approvals = $leave->approvals ?? [];
        $approvals[] = ['role' => $user->role, 'by' => $user->name, 'status' => $status, 'at' => now()->toDateTimeString()];
        $final = $status === 'rejected' || ! $flow || $leave->stage + 1 >= count($flow);
        $leave->update([
            'approvals' => $approvals, 'decision_note' => $note, 'decided_by' => $user->id,
            'status' => $final ? $status : 'pending', 'stage' => $final ? $leave->stage : $leave->stage + 1,
        ]);
        Audit::log("leave.$status", "leave #{$leave->id}");

        return $leave;
    }
}
