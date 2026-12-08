<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\JobOpening;
use App\Models\LeaveRequest;
use App\Models\Loan;
use App\Services\ReportService;
use App\Support\Audit;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $today = Carbon::today()->toDateString();
        $ids = $user->visibleEmployeeIds();
        $scope = fn ($q) => $ids === null ? $q : $q->whereIn('employee_id', $ids);
        $att = $scope(Attendance::where('date', $today))->get();

        return [
            'stats' => [
                'employees' => Employee::where('status', 'active')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->count(),
                'present_today' => $att->whereIn('status', ['present', 'late', 'half_day'])->count(),
                'late_today' => $att->where('status', 'late')->count(),
                'on_leave_today' => $scope(LeaveRequest::where('status', 'approved')->where('from_date', '<=', $today)->where('to_date', '>=', $today))->count(),
                'pending_leaves' => $scope(LeaveRequest::where('status', 'pending'))->count(),
                'pending_expenses' => $scope(Expense::where('status', 'pending'))->count(),
                'pending_loans' => $user->isHr() ? Loan::where('status', 'pending')->count() : 0,
                'open_jobs' => JobOpening::where('status', 'open')->count(),
            ],
            'departments' => $user->isHr() ? $this->reports->headcount() : [],
            'payroll' => $user->isHr() ? $this->reports->payroll() : [],
            'announcements' => Announcement::orderByDesc('id')->limit(5)->get(),
            'meetings' => \App\Models\Meeting::where('date', '>=', $today)->orderBy('date')->limit(5)->get(),
        ];
    }

    public function attendanceReport(Request $request)
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];

        return $this->reports->attendance($month, $request->user()->visibleEmployeeIds());
    }

    public function dailyReport(Request $request)
    {
        $date = $request->validate(['date' => 'required|date_format:Y-m-d'])['date'];

        return $this->reports->daily($date, $request->user()->visibleEmployeeIds());
    }

    public function timeCardReport(Request $request)
    {
        $month = $request->validate(['month' => 'required|date_format:Y-m'])['month'];

        return $this->reports->timeCard($month, $request->user()->visibleEmployeeIds());
    }

    public function leaveReport(Request $request)
    {
        $year = (int) $request->validate(['year' => 'required|integer|between:2000,2100'])['year'];

        return $this->reports->leave($year, $request->user()->visibleEmployeeIds());
    }

    public function headcountReport()
    {
        return $this->reports->headcount();
    }

    public function payrollReport()
    {
        return $this->reports->payroll();
    }

    public function auditLogs(Request $request)
    {
        return AuditLog::with('user:id,name')->orderByDesc('id')->paginate($this->perPage($request));
    }

    /** Company details for invoices; readable by the accounts team. */
    public function company()
    {
        return collect(Settings::all())->only(['company_name', 'company_address', 'company_phone', 'company_email', 'vat_reg_no', 'tin_no', 'default_vat_rate', 'invoice_footer', 'currency'])->all();
    }

    public function settings()
    {
        return Settings::all();
    }

    public function saveSettings(Request $request)
    {
        $data = $request->validate([
            'company_name' => 'required|string|max:150',
            'company_address' => 'nullable|string|max:300',
            'company_phone' => 'nullable|string|max:40',
            'company_email' => 'nullable|email|max:150',
            'vat_reg_no' => 'nullable|string|max:60',
            'tin_no' => 'nullable|string|max:60',
            'default_vat_rate' => 'required|numeric|between:0,100',
            'invoice_footer' => 'nullable|string|max:500',
            'currency' => 'required|string|max:8',
            'weekend_days' => 'present|array|max:6',
            'weekend_days.*' => 'integer|between:0,6',
            'overtime_multiplier' => 'required|numeric|between:0,5',
            'monthly_work_hours' => 'required|numeric|between:1,400',
            'tax_free_limit' => 'required|numeric|min:0',
            'tax_free_limit_female' => 'required|numeric|min:0',
            'tax_slabs' => 'required|array|min:1',
            'tax_slabs.*' => 'array|size:2',
            'tax_slabs.*.0' => 'nullable|numeric|min:0',
            'tax_slabs.*.1' => 'required|numeric|between:0,100',
            'tax_salary_exempt_fraction' => 'required|numeric|between:0,1',
            'tax_salary_exempt_cap' => 'required|numeric|min:0',
            'minimum_tax' => 'required|numeric|min:0',
            'absence_basis' => 'required|in:working,calendar',
            'overtime_rate_base' => 'required|in:basic,gross',
            'overtime' => 'required|array',
            'overtime.mode' => 'required|in:manual,auto_review,auto_approve',
            'overtime.min_minutes' => 'required|integer|min:0|max:240',
            'overtime.round_minutes' => 'required|integer|min:1|max:60',
            'overtime.max_hours_per_day' => 'required|numeric|min:0.25|max:16',
            'overtime.holiday_max_hours' => 'required|numeric|min:0.25|max:24',
            'overtime.count_holiday_work' => 'required|boolean',
            'leave_flow' => 'present|array|max:3',
            'leave_flow.*' => 'in:manager,hr,admin',
            'late_policy' => 'required|array',
            'late_policy.late_count' => 'required|integer|min:1|max:31',
            'late_policy.deduct_days' => 'required|integer|min:1|max:31',
            'late_policy.order' => 'present|array',
            'late_policy.order.*' => 'string|max:80',
            'late_policy.repeat' => 'required|boolean',
            'late_policy.count_early_out' => 'required|boolean',
        ]);
        Settings::set($data);
        Audit::log('settings.update');

        return Settings::all();
    }
}
