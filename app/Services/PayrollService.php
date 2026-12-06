<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeePayHead;
use App\Models\LateLeaveDeduction;
use App\Models\Expense;
use App\Models\LeaveRequest;
use App\Models\Loan;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryAdjustment;
use App\Support\Audit;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PayrollService
{
    public function __construct(private OvertimeService $overtime, private FormulaEvaluator $formula) {}

    /** Create (or recalculate) the draft payroll for a month. */
    public function generate(string $month, ?int $userId = null): PayrollRun
    {
        return DB::transaction(function () use ($month, $userId) {
            $run = PayrollRun::firstOrCreate(['month' => $month], ['status' => 'draft', 'created_by' => $userId]);
            $run->refresh();
            abort_unless($run->status === 'draft', 422, "Payroll for $month is already {$run->status} and locked.");

            // Release expenses claimed by the previous draft before recalculating.
            Expense::whereIn('payslip_id', $run->payslips()->select('id'))->update(['payslip_id' => null]);
            $run->payslips()->delete();

            $start = Carbon::createFromFormat('Y-m-d', "$month-01")->startOfDay();
            $from = $start->toDateString();
            $to = $start->copy()->endOfMonth()->toDateString();
            $settings = Settings::all();
            $workingDates = WorkCalendar::workingDates($from, $to);
            abort_if($workingDates === [], 422, 'This month has no working days.');

            // Anyone employed during part of the month; inactive staff without an exit date are on hold.
            $employees = Employee::where('salary_held_up', false)->where('join_date', '<=', $to)
                ->where(fn ($q) => $q
                    ->where(fn ($a) => $a->where('status', 'active')->where(fn ($x) => $x->whereNull('exit_date')->orWhere('exit_date', '>=', $from)))
                    ->orWhere('exit_date', '>=', $from))
                ->get();

            foreach ($employees as $employee) {
                $this->payslip($run, $employee, $from, $to, $workingDates, $settings);
            }

            $slips = $run->payslips()->get();
            $run->update([
                'total_gross' => $slips->sum('gross'),
                'total_deductions' => $slips->sum('total_deductions'),
                'total_net' => $slips->sum('net'),
                'employee_count' => $slips->count(),
            ]);
            Audit::log('payroll.generate', $month);

            return $run->fresh();
        });
    }

    private function payslip(PayrollRun $run, Employee $e, string $from, string $to, array $workingDates, array $s): void
    {
        $fixed = $e->grossSalary();
        $working = count($workingDates);
        $daysInMonth = (int) date('t', strtotime($from));
        $calendar = $s['absence_basis'] === 'calendar';

        $leaveDays = [];
        $leaves = LeaveRequest::with('leaveType')->where('employee_id', $e->id)->where('status', 'approved')
            ->where('from_date', '<=', $to)->where('to_date', '>=', $from)->get();
        foreach ($leaves as $leave) {
            foreach ($workingDates as $date) {
                if ($date >= $leave->from_date && $date <= $leave->to_date) {
                    $leaveDays[$date] = $leave->leaveType->is_paid;
                }
            }
        }

        $attendance = Attendance::where('employee_id', $e->id)->whereBetween('date', [$from, $to])->get()->keyBy('date');

        $unpaid = 0.0;
        $notEmployed = 0;
        foreach ($workingDates as $date) {
            if ($date < $e->join_date || ($e->exit_date && $date > $e->exit_date)) {
                $notEmployed++;
            } elseif (isset($leaveDays[$date])) {
                $unpaid += $leaveDays[$date] ? 0 : 1;
            } elseif ($row = $attendance->get($date)) {
                $unpaid += match ($row->status) {
                    'absent' => 1, 'half_day' => 0.5, default => 0
                };
            }
        }
        if ($calendar) {
            // Days outside the employment period, counted on the calendar.
            $outside = 0;
            for ($d = 1; $d <= $daysInMonth; $d++) {
                $date = sprintf('%s-%02d', $run->month, $d);
                $outside += ($date < $e->join_date || ($e->exit_date && $date > $e->exit_date)) ? 1 : 0;
            }
            $absence = round($fixed * min(1, ($unpaid + $outside) / $daysInMonth), 2);
            $perDay = $fixed / $daysInMonth;
        } else {
            $absence = round($fixed * min(1, ($unpaid + $notEmployed) / $working), 2);
            $perDay = $fixed / $working;
        }

        $otMinutes = $e->overtime_enabled ? $this->overtime->approvedMinutes($e->id, $run->month) : 0;
        $otBase = $s['overtime_rate_base'] === 'gross' ? $fixed : $e->basic_salary;
        $overtime = round(($otBase / $s['monthly_work_hours']) * $s['overtime_multiplier'] * ($otMinutes / 60), 2);

        $adjustments = SalaryAdjustment::where('employee_id', $e->id)->where('month', $run->month)->get();
        $bonus = (float) $adjustments->where('type', 'bonus')->sum('amount');
        $other = (float) $adjustments->where('type', 'deduction')->sum('amount');

        // Pay heads: the latest assignment of each head that is effective by the end of the month.
        $headIncome = $headDeduction = 0.0;
        $headLines = [];
        $assigned = EmployeePayHead::with('payHead')->where('employee_id', $e->id)->where('effective_date', '<=', $to)
            ->orderBy('effective_date')->get()->keyBy('pay_head_id');
        foreach ($assigned as $a) {
            $head = $a->payHead;
            if (! $head->is_active || ($head->requires_full_attendance && $unpaid > 0)) {
                continue;
            }
            try {
                $amount = $this->formula->evaluate($head->formula, FormulaVars::for($e));
            } catch (\Throwable) {
                continue;
            }
            if ($amount <= 0) {
                continue;
            }
            $headLines[] = ['name' => $head->name, 'type' => $head->type, 'amount' => $amount];
            $head->type === 'income' ? $headIncome += $amount : $headDeduction += $amount;
        }

        $lateDays = (int) LateLeaveDeduction::where('employee_id', $e->id)->where('month', $run->month)->where('kind', 'salary')->sum('days');
        $lateDeduction = round(min($fixed, $perDay * $lateDays), 2);

        $expenses = Expense::where('employee_id', $e->id)->where('status', 'approved')
            ->whereNull('payslip_id')->where('date', '<=', $to)->get();
        $reimbursement = (float) $expenses->sum('amount');

        $payableRatio = $fixed > 0 ? max(0, $fixed - $absence) / $fixed : 0;
        $pf = round($e->basic_salary * $payableRatio * $e->pf_percent / 100, 2);
        $earned = $fixed - $absence + $overtime + $bonus + $headIncome;
        $tax = $e->tax_enabled && $earned > 0 ? $this->monthlyTax($e, $s, $bonus, $headIncome) : 0.0;

        $gross = round($fixed + $overtime + $bonus + $reimbursement + $headIncome, 2);
        $fixedCuts = $absence + $lateDeduction + $headDeduction + $pf + $tax + $other;

        // Loan installments never push the net pay below zero.
        $available = max(0, $gross - $fixedCuts);
        $loanTotal = 0.0;
        $loanLines = [];
        foreach (Loan::where('employee_id', $e->id)->where('status', 'approved')->orderBy('id')->get() as $loan) {
            $reserved = $this->reservedForLoan($e->id, $loan->id, $run->id);
            $amount = round(min($loan->installment, $loan->amount - $loan->paid - $reserved, $available - $loanTotal), 2);
            if ($amount > 0) {
                $loanTotal += $amount;
                $loanLines[] = ['loan_id' => $loan->id, 'amount' => $amount];
            }
        }

        $deductions = round(min($gross, $fixedCuts + $loanTotal), 2);

        $slip = Payslip::create([
            'payroll_run_id' => $run->id,
            'employee_id' => $e->id,
            'basic' => $e->basic_salary,
            'allowances' => $fixed - $e->basic_salary,
            'overtime' => $overtime,
            'bonus' => $bonus,
            'reimbursement' => $reimbursement,
            'head_income' => $headIncome,
            'head_deduction' => $headDeduction,
            'late_deduction' => $lateDeduction,
            'gross' => $gross,
            'absence_deduction' => $absence,
            'tax' => $tax,
            'provident_fund' => $pf,
            'employer_pf' => $pf,
            'loan_deduction' => $loanTotal,
            'other_deduction' => $other,
            'total_deductions' => $deductions,
            'net' => round($gross - $deductions, 2),
            'working_days' => $working,
            'unpaid_days' => $unpaid + $notEmployed,
            'breakdown' => [
                'house_rent' => $e->house_rent, 'medical_allowance' => $e->medical_allowance,
                'transport_allowance' => $e->transport_allowance, 'other_allowance' => $e->other_allowance,
                'overtime_minutes' => $otMinutes, 'late_days' => $lateDays, 'heads' => $headLines, 'loans' => $loanLines,
                'adjustments' => $adjustments->map->only(['type', 'title', 'amount'])->values()->all(),
            ],
        ]);

        Expense::whereKey($expenses->pluck('id'))->update(['payslip_id' => $slip->id]);
    }

    /** Amount already scheduled for a loan on payslips that are not yet paid. */
    private function reservedForLoan(int $employeeId, int $loanId, int $currentRunId): float
    {
        return (float) Payslip::where('employee_id', $employeeId)->where('payroll_run_id', '!=', $currentRunId)
            ->whereHas('payrollRun', fn ($q) => $q->where('status', '!=', 'paid'))
            ->get()
            ->sum(fn ($slip) => collect($slip->breakdown['loans'] ?? [])->where('loan_id', $loanId)->sum('amount'));
    }

    /** Estimated monthly TDS: annualise salary, apply the exemption and slabs, divide by 12. */
    public function monthlyTax(Employee $e, array $s, float $oneOff = 0, float $recurring = 0): float
    {
        $female = $e->gender === 'female';
        $base = ($e->grossSalary() + $recurring) * 12;
        $annual = $this->annualTax($base, $female, $s);
        $tax = $annual / 12;
        if ($oneOff > 0) {
            $tax += $this->annualTax($base + $oneOff, $female, $s) - $annual;
        }

        return round($tax, 2);
    }

    public function annualTax(float $income, bool $female, array $s): float
    {
        $taxable = $income - min($income * $s['tax_salary_exempt_fraction'], $s['tax_salary_exempt_cap']);
        $remaining = $taxable - ($female ? $s['tax_free_limit_female'] : $s['tax_free_limit']);
        if ($remaining <= 0) {
            return 0;
        }
        $tax = 0;
        foreach ($s['tax_slabs'] as [$width, $rate]) {
            $part = $width === null ? $remaining : min($remaining, $width);
            $tax += $part * $rate / 100;
            $remaining -= $part;
            if ($remaining <= 0) {
                break;
            }
        }

        return round(max($tax, $s['minimum_tax']), 2);
    }

    public function approve(PayrollRun $run): PayrollRun
    {
        abort_unless($run->status === 'draft', 422, 'Only a draft payroll can be approved.');
        $run->update(['status' => 'approved']);
        Audit::log('payroll.approve', $run->month);

        return $run;
    }

    public function markPaid(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $locked = PayrollRun::lockForUpdate()->findOrFail($run->id);
            abort_unless($locked->status === 'approved', 422, 'Approve the payroll before marking it paid.');

            foreach ($locked->payslips as $slip) {
                foreach ($slip->breakdown['loans'] ?? [] as $line) {
                    if ($loan = Loan::find($line['loan_id'])) {
                        $loan->paid = round($loan->paid + $line['amount'], 2);
                        $loan->status = $loan->paid >= $loan->amount ? 'closed' : $loan->status;
                        $loan->save();
                    }
                }
                Expense::where('payslip_id', $slip->id)->update(['status' => 'reimbursed']);
            }
            $locked->update(['status' => 'paid', 'paid_at' => now()]);
            Audit::log('payroll.paid', $locked->month);

            return $locked;
        });
    }

    public function delete(PayrollRun $run): void
    {
        abort_unless($run->status === 'draft', 422, 'Only a draft payroll can be deleted.');
        DB::transaction(function () use ($run) {
            Expense::whereIn('payslip_id', $run->payslips()->select('id'))->update(['payslip_id' => null]);
            Audit::log('payroll.delete', $run->month);
            $run->delete();
        });
    }
}
