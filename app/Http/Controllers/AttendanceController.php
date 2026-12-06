<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Employee;
use App\Services\AttendanceService;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function __construct(private AttendanceService $service) {}

    public function index(Request $request)
    {
        $request->validate(['date' => 'nullable|date_format:Y-m-d', 'month' => 'nullable|date_format:Y-m']);

        return $this->visible(Attendance::with('employee:id,name,code'), $request)
            ->when($request->query('date'), fn ($q, $v) => $q->where('date', $v))
            ->when($request->query('month'), fn ($q, $v) => $q->where('date', 'like', "$v-%"))
            ->when($request->query('employee_id'), fn ($q, $v) => $q->where('employee_id', $v))
            ->orderByDesc('date')->orderBy('employee_id')->paginate($this->perPage($request));
    }

    public function today(Request $request)
    {
        return ['record' => Attendance::where('employee_id', $request->user()->employeeId())->where('date', Carbon::today()->toDateString())->first()];
    }

    public function checkIn(Request $request)
    {
        $employee = $this->self($request);
        $date = Carbon::today()->toDateString();
        abort_if(Attendance::where('employee_id', $employee->id)->where('date', $date)->whereNotNull('check_in')->exists(), 422, 'Already checked in today.');

        return $this->service->save($employee, $date, ['check_in' => now()->format('H:i'), 'status' => 'present']);
    }

    public function checkOut(Request $request)
    {
        $employee = $this->self($request);
        // Also look at yesterday so night shifts can check out after midnight.
        $row = Attendance::where('employee_id', $employee->id)
            ->where('date', '>=', Carbon::yesterday()->toDateString())
            ->whereNotNull('check_in')->whereNull('check_out')->orderByDesc('date')->first();
        abort_unless($row, 422, 'No open check-in found.');

        return $this->service->save($employee, $row->date, ['check_out' => now()->format('H:i')]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'status' => 'required|in:present,late,absent,half_day,leave',
            'check_in' => 'nullable|date_format:H:i',
            'check_out' => 'nullable|date_format:H:i',
            'note' => 'nullable|string|max:250',
        ]);
        $row = $this->service->save(Employee::findOrFail($data['employee_id']), $data['date'], collect($data)->except(['employee_id', 'date'])->all());
        Audit::log('attendance.save', "employee #{$data['employee_id']} {$data['date']}");

        return $row;
    }

    public function destroy(Attendance $attendance)
    {
        Audit::log('attendance.delete', "employee #{$attendance->employee_id} {$attendance->date}");
        $attendance->delete();

        return response()->noContent();
    }

    public function markAbsent(Request $request)
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d']);
        $count = $this->service->markAbsentees($data['date']);
        Audit::log('attendance.mark-absent', $data['date']);

        return ['message' => "$count employee(s) marked absent."];
    }

    /** Import rows from a CSV export of a biometric device: code,date,check_in,check_out */
    public function import(Request $request)
    {
        $request->validate(['file' => 'required|file|mimes:csv,txt|max:2048']);
        $handle = fopen($request->file('file')->getRealPath(), 'r');
        $employees = Employee::with('shift')->get()->keyBy('code');
        $imported = 0;
        $errors = [];
        $line = 0;

        while (($row = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            [$code, $date, $in, $out] = array_pad(array_map(fn ($v) => trim((string) $v), $row), 4, '');
            $code = ltrim($code, "\xEF\xBB\xBF");
            if ($line === 1 && strtolower($code) === 'code') {
                continue;
            }
            $valid = validator(compact('date', 'in', 'out'), [
                'date' => 'required|date_format:Y-m-d|before_or_equal:today',
                'in' => 'required|date_format:H:i',
                'out' => 'nullable|date_format:H:i',
            ])->passes();
            if (! $valid || ! isset($employees[$code])) {
                $errors[] = "Line $line skipped";

                continue;
            }
            $this->service->save($employees[$code], $date, ['check_in' => $in, 'check_out' => $out ?: null, 'status' => 'present']);
            $imported++;
        }
        fclose($handle);
        Audit::log('attendance.import', "$imported rows");

        return ['message' => "Imported $imported row(s).".($errors ? ' '.implode(', ', array_slice($errors, 0, 10)) : '')];
    }

    private function self(Request $request): Employee
    {
        $employee = $request->user()->employee;
        abort_unless($employee && $employee->status === 'active', 422, 'Your login is not linked to an active employee.');

        return $employee;
    }
}
