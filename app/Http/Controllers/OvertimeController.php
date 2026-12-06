<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Services\OvertimeService;
use App\Support\Audit;
use Illuminate\Http\Request;

class OvertimeController extends Controller
{
    public function __construct(private OvertimeService $service) {}

    public function index(Request $request)
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];

        return [
            'locked' => $this->service->isLocked($month),
            'entries' => OvertimeEntry::with('employee:id,name,code')->where('month', $month)
                ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
                ->orderBy('employee_id')->orderBy('date')->get(),
        ];
    }

    public function generate(Request $request)
    {
        $data = $request->validate(['month' => 'required|date_format:Y-m', 'employee_id' => 'nullable|exists:employees,id']);
        $r = $this->service->generate($data['month'], $data['employee_id'] ?? null);
        Audit::log('overtime.generate', $data['month']);

        return ['message' => "{$r['created']} created, {$r['updated']} updated, {$r['removed']} removed, {$r['skipped']} left as they were ({$r['employees']} employees)."];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'required|exists:employees,id', 'month' => 'required|date_format:Y-m',
            'date' => 'nullable|date_format:Y-m-d', 'hours' => 'required|numeric|min:0.25|max:200', 'note' => 'nullable|string|max:190',
        ]);
        $this->service->assertOpen($data['month']);
        abort_unless(Employee::whereKey($data['employee_id'])->where('overtime_enabled', true)->exists(), 422, 'Overtime is not enabled for this employee.');
        $row = OvertimeEntry::create(['employee_id' => $data['employee_id'], 'month' => $data['month'], 'date' => $data['date'] ?? null,
            'minutes' => (int) round($data['hours'] * 60), 'source' => 'manual', 'status' => 'approved', 'note' => $data['note'] ?? null]);
        Audit::log('overtime.manual', "#{$row->id}");

        return response()->json($row, 201);
    }

    public function status(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer', 'status' => 'required|in:approved,rejected,draft']);
        $rows = OvertimeEntry::whereIn('id', $data['ids'])->get();
        foreach ($rows->pluck('month')->unique() as $month) {
            $this->service->assertOpen($month);
        }
        OvertimeEntry::whereIn('id', $rows->pluck('id'))->update(['status' => $data['status']]);
        Audit::log("overtime.{$data['status']}", $rows->count().' rows');

        return ['message' => $rows->count().' row(s) updated.'];
    }

    public function destroy(OvertimeEntry $entry)
    {
        $this->service->assertOpen($entry->month);
        $entry->delete();

        return response()->noContent();
    }
}
