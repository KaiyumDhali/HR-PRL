<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Loan;
use App\Support\Audit;
use Illuminate\Http\Request;

class DecisionController extends Controller
{
    public function expense(Request $request, Expense $expense)
    {
        $status = $request->validate(['status' => 'required|in:approved,rejected'])['status'];
        abort_unless($request->user()->canDecideFor($expense->employee_id), 403, 'You cannot decide this claim.');
        abort_unless($expense->status === 'pending', 422, 'Already decided.');
        $expense->update(['status' => $status, 'decided_by' => $request->user()->id]);
        Audit::log("expense.$status", "#{$expense->id}");

        return $expense;
    }

    public function loan(Request $request, Loan $loan)
    {
        $status = $request->validate(['status' => 'required|in:approved,rejected'])['status'];
        abort_unless($request->user()->isHr() && $request->user()->canDecideFor($loan->employee_id), 403, 'You cannot decide this loan.');
        abort_unless($loan->status === 'pending', 422, 'Already decided.');
        $loan->update(['status' => $status]);
        Audit::log("loan.$status", "#{$loan->id}");

        return $loan;
    }
}
