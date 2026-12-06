<?php

namespace App\Http\Controllers;

use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\PayrollService;
use App\Support\Settings;
use Illuminate\Http\Request;

class PayrollController extends Controller
{
    public function __construct(private PayrollService $service) {}

    public function index(Request $request)
    {
        return PayrollRun::orderByDesc('month')->paginate($this->perPage($request));
    }

    public function show(PayrollRun $run)
    {
        return $run->load('payslips.employee:id,name,code');
    }

    public function generate(Request $request)
    {
        $data = $request->validate(['month' => 'required|date_format:Y-m']);

        return $this->service->generate($data['month'], $request->user()->id);
    }

    public function approve(PayrollRun $run)
    {
        return $this->service->approve($run);
    }

    public function pay(PayrollRun $run)
    {
        return $this->service->markPaid($run);
    }

    public function destroy(PayrollRun $run)
    {
        $this->service->delete($run);

        return response()->noContent();
    }

    /** Bank transfer sheet. */
    public function export(PayrollRun $run)
    {
        $rows = $run->payslips()->with('employee')->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            // Prefix formula characters so spreadsheet apps treat them as text.
            $safe = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'$v" : $v;
            fputcsv($out, ['Code', 'Name', 'Bank', 'Account', 'Gross', 'Deductions', 'Tax', 'PF', 'Net'], escape: '');
            foreach ($rows as $p) {
                fputcsv($out, [$safe($p->employee->code), $safe($p->employee->name), $safe($p->employee->bank_name), $safe($p->employee->bank_account), $p->gross, $p->total_deductions, $p->tax, $p->provident_fund, $p->net], escape: '');
            }
            fclose($out);
        }, "payroll-{$run->month}.csv", ['Content-Type' => 'text/csv']);
    }

    /** Payslips for the signed-in user (only once approved). HR may pass employee_id. */
    public function payslips(Request $request)
    {
        $user = $request->user();
        $id = $user->isHr() && $request->query('employee_id') ? $request->query('employee_id') : $user->employeeId();

        return Payslip::with(['payrollRun:id,month,status', 'employee:id,name,code'])
            ->where('employee_id', $id)
            ->whereHas('payrollRun', fn ($q) => $q->where('status', '!=', 'draft'))
            ->orderByDesc('id')->paginate($this->perPage($request));
    }

    public function payslip(Request $request, Payslip $payslip)
    {
        $user = $request->user();
        $payslip->load(['payrollRun', 'employee.department', 'employee.designation']);
        abort_unless($user->isHr() || ($payslip->employee_id === $user->employeeId() && $payslip->payrollRun->status !== 'draft'), 403);

        return $payslip->toArray() + ['company' => ['name' => Settings::get('company_name'), 'address' => Settings::get('company_address')]];
    }
}
