<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRequest;
use App\Services\AttendanceService;
use App\Support\Audit;
use Illuminate\Http\Request;

class AttendanceRequestController extends Controller
{
    public function __construct(private AttendanceService $attendance) {}

    public function index(Request $request)
    {
        return $this->visible(AttendanceRequest::with('employee:id,name,code'), $request)
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('id')->paginate($this->perPage($request));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'nullable|exists:employees,id',
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'type' => 'required|in:delay_in,early_out,out_of_office',
            'expected_time' => 'nullable|date_format:H:i',
            'remarks' => 'nullable|string|max:190',
            'approve_now' => 'nullable|boolean',
        ]);
        $user = $request->user();
        $employeeId = $user->isHr() && ! empty($data['employee_id']) ? (int) $data['employee_id'] : $user->employeeId();
        abort_unless($employeeId, 422, 'Select an employee.');
        abort_if(AttendanceRequest::where(['employee_id' => $employeeId, 'date' => $data['date'], 'type' => $data['type']])->whereIn('status', ['pending', 'approved'])->exists(), 422, 'A request for this day already exists.');

        $row = AttendanceRequest::create(['employee_id' => $employeeId, 'date' => $data['date'], 'type' => $data['type'],
            'expected_time' => $data['expected_time'] ?? null, 'remarks' => $data['remarks'] ?? null]);
        if ($user->isHr() && ! empty($data['approve_now'])) {
            $this->approve($row, $user->id);
        }
        Audit::log('attendance-request.create', "#{$row->id}");

        return response()->json($row, 201);
    }

    public function decide(Request $request, AttendanceRequest $attendanceRequest)
    {
        $status = $request->validate(['status' => 'required|in:approved,rejected'])['status'];
        abort_unless($request->user()->canDecideFor($attendanceRequest->employee_id), 403, 'You cannot decide this request.');
        abort_unless($attendanceRequest->status === 'pending', 422, 'Already decided.');
        $status === 'approved' ? $this->approve($attendanceRequest, $request->user()->id) : $attendanceRequest->update(['status' => 'rejected', 'decided_by' => $request->user()->id]);
        Audit::log("attendance-request.$status", "#{$attendanceRequest->id}");

        return $attendanceRequest;
    }

    public function destroy(Request $request, AttendanceRequest $attendanceRequest)
    {
        $user = $request->user();
        abort_unless($user->isHr() || ($attendanceRequest->employee_id === $user->employeeId() && $attendanceRequest->status === 'pending'), 403);
        abort_unless($attendanceRequest->status === 'pending', 422, 'Only pending requests can be removed.');
        $attendanceRequest->delete();

        return response()->noContent();
    }

    private function approve(AttendanceRequest $row, int $userId): void
    {
        $row->update(['status' => 'approved', 'decided_by' => $userId]);
        $this->attendance->applyRequest($row);
    }
}
