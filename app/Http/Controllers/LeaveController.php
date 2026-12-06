<?php

namespace App\Http\Controllers;

use App\Models\LeaveRequest;
use App\Services\LeaveService;
use App\Support\Audit;
use Illuminate\Http\Request;

class LeaveController extends Controller
{
    public function __construct(private LeaveService $service) {}

    public function index(Request $request)
    {
        $page = $this->visible(LeaveRequest::with(['employee:id,name,code', 'leaveType:id,name']), $request)
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('id')->paginate($this->perPage($request));
        $page->getCollection()->each(fn ($l) => $l->setAttribute('waiting_for', $this->service->waitingFor($l)));

        return $page;
    }

    public function balances(Request $request)
    {
        $id = (int) ($request->query('employee_id') ?: $request->user()->employeeId());
        if (! $id) {
            return [];
        }
        $visible = $request->user()->visibleEmployeeIds();
        abort_unless($visible === null || in_array($id, $visible), 403);

        return $this->service->balances($id, (int) ($request->query('year') ?: now()->year));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'nullable|exists:employees,id',
            'leave_type_id' => 'required|exists:leave_types,id',
            'from_date' => 'required|date_format:Y-m-d',
            'to_date' => 'required|date_format:Y-m-d|after_or_equal:from_date',
            'reason' => 'nullable|string|max:500',
        ]);
        $user = $request->user();
        $employeeId = $user->isHr() && ! empty($data['employee_id']) ? (int) $data['employee_id'] : $user->employeeId();
        abort_unless($employeeId, 422, 'Select an employee.');

        return response()->json($this->service->apply($employeeId, $data), 201);
    }

    public function decide(Request $request, LeaveRequest $leave)
    {
        $data = $request->validate(['status' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:250']);

        return $this->service->decide($leave, $request->user(), $data['status'], $data['note'] ?? null);
    }

    public function cancel(Request $request, LeaveRequest $leave)
    {
        $user = $request->user();
        $own = $leave->employee_id === $user->employeeId();
        abort_unless($user->isHr() || ($own && $leave->status === 'pending'), 403);
        abort_unless(in_array($leave->status, ['pending', 'approved']), 422, 'Nothing to cancel.');
        $leave->update(['status' => 'cancelled']);
        Audit::log('leave.cancelled', "leave #{$leave->id}");

        return $leave;
    }
}
