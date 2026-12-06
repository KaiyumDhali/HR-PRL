<?php

namespace App\Http\Controllers;

use App\Services\LateLeaveService;
use Illuminate\Http\Request;

class LateLeaveController extends Controller
{
    public function __construct(private LateLeaveService $service) {}

    public function index(Request $request)
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];

        return $this->service->report($month);
    }

    public function apply(Request $request)
    {
        $data = $request->validate([
            'month' => 'required|date_format:Y-m', 'employee_id' => 'required|exists:employees,id',
            'deductions' => 'present|array', 'deductions.*.type' => 'required|string|max:80', 'deductions.*.days' => 'required|integer|min:0|max:31',
        ]);
        $this->service->apply($data['month'], $data['employee_id'], $data['deductions'], $request->user()->id);

        return ['message' => 'Saved.'];
    }

    public function applyAll(Request $request)
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];

        return ['message' => $this->service->applyAll($month, $request->user()->id).' employee(s) updated.'];
    }
}
