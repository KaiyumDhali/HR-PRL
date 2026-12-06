<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\LeaveEntitlement;
use App\Support\Audit;
use Illuminate\Http\Request;

class LeaveEntitlementController extends Controller
{
    /** Set yearly leave days for one employee, or for everyone (optionally one department / branch). */
    public function set(Request $request)
    {
        $data = $request->validate([
            'year' => 'required|integer|between:2000,2100', 'leave_type_id' => 'required|exists:leave_types,id', 'days' => 'required|numeric|min:0|max:366',
            'employee_id' => 'nullable|exists:employees,id', 'department_id' => 'nullable|exists:departments,id', 'branch_id' => 'nullable|exists:branches,id',
        ]);
        $ids = Employee::where('status', 'active')
            ->when($data['employee_id'] ?? null, fn ($q, $v) => $q->whereKey($v))
            ->when($data['department_id'] ?? null, fn ($q, $v) => $q->where('department_id', $v))
            ->when($data['branch_id'] ?? null, fn ($q, $v) => $q->where('branch_id', $v))->pluck('id');
        foreach ($ids as $id) {
            LeaveEntitlement::updateOrCreate(['employee_id' => $id, 'leave_type_id' => $data['leave_type_id'], 'year' => $data['year']], ['days' => $data['days']]);
        }
        Audit::log('leave-entitlement.set', "{$ids->count()} employees");

        return ['message' => "Updated {$ids->count()} employee(s)."];
    }
}
