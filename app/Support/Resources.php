<?php

namespace App\Support;

use App\Models;
use App\Models\Employee;
use App\Services\FormulaEvaluator;
use App\Services\FormulaVars;

/**
 * Configuration for the generic CRUD API.
 *  read / write : roles allowed
 *  own          : column used to restrict non-HR users to their own (or team's) rows
 *  self         : any user with an employee profile may create (for themself) and delete while pending
 */
class Resources
{
    private const ALL = ['admin', 'hr', 'manager', 'employee'];

    private const HR = ['admin', 'hr'];

    private const LEAD = ['admin', 'hr', 'manager'];

    public static function get(string $name): array
    {
        $employee = 'required|exists:employees,id';
        $date = 'required|date_format:Y-m-d';
        $emp = 'employee:id,name,code';

        $master = fn (string $model, string $table) => [
            'model' => $model, 'read' => self::ALL, 'write' => self::HR, 'search' => ['name', 'code'],
            'rules' => ['name' => "required|string|max:120|unique:$table,name,{id}", 'code' => 'nullable|string|max:20'],
        ];
        $mine = fn (string $model, array $rules, array $search) => [
            'model' => $model, 'read' => self::ALL, 'write' => self::HR, 'own' => 'employee_id', 'selfOnly' => true,
            'with' => [$emp], 'search' => $search, 'rules' => ['employee_id' => $employee] + $rules,
        ];
        $formula = ['required', 'string', 'max:200', function ($attr, $value, $fail) {
            if (! app(FormulaEvaluator::class)->isValid($value, FormulaVars::sample())) {
                $fail('The formula is not valid. Use numbers, + - * / ( ) and {Basic Salary} or {Gross}.');
            }
        }];
        $leaveOf = fn ($r) => Employee::find($r->employee_id);

        $map = [
            'branches' => $master(Models\Branch::class, 'branches'),
            'sections' => $master(Models\Section::class, 'sections'),
            'lines' => $master(Models\Line::class, 'lines'),
            'grades' => $master(Models\Grade::class, 'grades'),
            'employee-types' => $master(Models\EmployeeType::class, 'employee_types'),
            'salary-sections' => $master(Models\SalarySection::class, 'salary_sections'),
            'educations' => $mine(Models\EmployeeEducation::class, ['degree' => 'required|string|max:120', 'institution' => 'required|string|max:150', 'passing_year' => 'nullable|digits:4', 'result' => 'nullable|string|max:40'], ['degree', 'institution']),
            'job-histories' => $mine(Models\EmployeeJobHistory::class, ['company' => 'required|string|max:150', 'position' => 'required|string|max:120', 'from_date' => 'nullable|date_format:Y-m-d', 'to_date' => 'nullable|date_format:Y-m-d|after_or_equal:from_date', 'notes' => 'nullable|string'], ['company', 'position']),
            'job-responsibilities' => $mine(Models\EmployeeJobResponsibility::class, ['title' => 'required|string|max:150', 'description' => 'nullable|string'], ['title']),
            'promotions' => [
                'model' => Models\Promotion::class, 'read' => self::HR, 'write' => self::HR, 'with' => [$emp, 'department:id,name', 'designation:id,title', 'branch:id,name'],
                'search' => ['description', 'effective_date'], 'order' => 'effective_date',
                'rules' => ['employee_id' => $employee, 'department_id' => 'nullable|exists:departments,id|required_without_all:designation_id,branch_id', 'designation_id' => 'nullable|exists:designations,id', 'branch_id' => 'nullable|exists:branches,id', 'effective_date' => $date, 'description' => 'nullable|string|max:190'],
                'afterStore' => function ($r) use ($leaveOf) {
                    if ($r->effective_date <= now()->toDateString()) {
                        $leaveOf($r)->update(array_filter($r->only(['department_id', 'designation_id', 'branch_id'])));
                        $r->update(['applied' => true]);
                    }
                },
            ],
            'resignations' => [
                'model' => Models\Resignation::class, 'read' => self::HR, 'write' => self::HR, 'with' => [$emp], 'search' => ['description'], 'order' => 'resignation_date', 'noEdit' => true,
                'rules' => ['employee_id' => $employee, 'notice_date' => 'nullable|date_format:Y-m-d', 'resignation_date' => $date, 'last_working_date' => $date.'|after_or_equal:resignation_date', 'description' => 'nullable|string|max:190'],
                'afterStore' => fn ($r) => $leaveOf($r)->separate($r->last_working_date, 'resignation'),
                'afterDelete' => fn ($r) => self::reinstate($r->employee_id, 'resignation'),
            ],
            'terminations' => [
                'model' => Models\Termination::class, 'read' => self::HR, 'write' => self::HR, 'with' => [$emp], 'search' => ['description'], 'order' => 'termination_date', 'noEdit' => true,
                'rules' => ['employee_id' => $employee, 'notice_date' => 'nullable|date_format:Y-m-d', 'termination_date' => $date, 'description' => 'nullable|string|max:190'],
                'afterStore' => fn ($r) => $leaveOf($r)->separate($r->termination_date, 'termination'),
                'afterDelete' => fn ($r) => self::reinstate($r->employee_id, 'termination'),
            ],
            'meetings' => [
                'model' => Models\Meeting::class, 'read' => self::ALL, 'write' => self::HR, 'search' => ['title', 'date'], 'order' => 'date',
                'rules' => ['title' => 'required|string|max:150', 'date' => $date, 'time' => 'nullable|date_format:H:i', 'branch_id' => 'nullable|exists:branches,id', 'department_ids' => 'nullable|array', 'department_ids.*' => 'exists:departments,id', 'employee_ids' => 'nullable|array', 'employee_ids.*' => 'exists:employees,id', 'note' => 'nullable|string'],
            ],
            'pay-heads' => [
                'model' => Models\PayHead::class, 'read' => self::HR, 'write' => self::HR, 'search' => ['name', 'type'],
                'rules' => ['name' => 'required|string|max:120|unique:pay_heads,name,{id}', 'type' => 'required|in:income,deduction', 'formula' => $formula, 'requires_full_attendance' => 'required|boolean', 'is_active' => 'required|boolean', 'remarks' => 'nullable|string|max:190'],
            ],
            'employee-pay-heads' => [
                'model' => Models\EmployeePayHead::class, 'read' => self::HR, 'write' => self::HR, 'with' => [$emp, 'payHead:id,name,type'], 'search' => ['effective_date'],
                'rules' => ['employee_id' => $employee, 'pay_head_id' => 'required|exists:pay_heads,id', 'effective_date' => $date],
            ],
            'leave-entitlements' => [
                'model' => Models\LeaveEntitlement::class, 'read' => self::ALL, 'write' => self::HR, 'own' => 'employee_id', 'selfOnly' => true,
                'with' => [$emp, 'leaveType:id,name'], 'search' => ['year'], 'rules' => ['employee_id' => $employee, 'leave_type_id' => 'required|exists:leave_types,id', 'year' => 'required|integer', 'days' => 'required|numeric|min:0'], 'noStore' => true, 'noEdit' => true,
            ],
            'departments' => [
                'model' => Models\Department::class, 'read' => self::ALL, 'write' => self::HR, 'search' => ['name', 'code'], 'count' => ['employees'],
                'rules' => ['name' => 'required|string|max:120|unique:departments,name,{id}', 'code' => 'nullable|string|max:20', 'description' => 'nullable|string'],
            ],
            'designations' => [
                'model' => Models\Designation::class, 'read' => self::ALL, 'write' => self::HR, 'search' => ['title', 'grade'], 'with' => ['department:id,name'],
                'rules' => ['title' => 'required|string|max:120', 'department_id' => 'nullable|exists:departments,id', 'grade' => 'nullable|string|max:30'],
            ],
            'shifts' => [
                'model' => Models\Shift::class, 'read' => self::ALL, 'write' => self::HR, 'search' => ['name'],
                'rules' => ['name' => 'required|string|max:80', 'start_time' => 'required|date_format:H:i', 'end_time' => 'required|date_format:H:i', 'grace_minutes' => 'required|integer|min:0|max:240', 'break_minutes' => 'required|integer|min:0|max:480'],
            ],
            'customer-types' => [
                'model' => Models\CustomerType::class, 'read' => ['admin', 'accountant'], 'write' => ['admin', 'accountant'], 'search' => ['name'],
                'rules' => ['name' => 'required|string|max:80|unique:customer_types,name,{id}'],
            ],
            'warehouses' => [
                'model' => Models\Warehouse::class, 'read' => ['admin', 'accountant'], 'write' => ['admin', 'accountant'], 'search' => ['name'],
                'rules' => ['name' => 'required|string|max:120|unique:warehouses,name,{id}', 'address' => 'nullable|string|max:250', 'is_active' => 'sometimes|boolean'],
            ],
            'holidays' => [
                'model' => Models\Holiday::class, 'read' => self::ALL, 'write' => self::HR, 'search' => ['name', 'date'], 'order' => 'date',
                'rules' => ['name' => 'required|string|max:120', 'date' => $date.'|unique:holidays,date,{id}', 'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:date', 'type' => 'required|in:public,festival,company'],
            ],
            'leave-types' => [
                'model' => Models\LeaveType::class, 'read' => self::ALL, 'write' => self::HR, 'search' => ['name'],
                'rules' => ['name' => 'required|string|max:80|unique:leave_types,name,{id}', 'days_per_year' => 'required|integer|min:0|max:366', 'is_paid' => 'required|boolean'],
            ],
            'salary-adjustments' => [
                'model' => Models\SalaryAdjustment::class, 'read' => self::ALL, 'write' => self::HR, 'own' => 'employee_id', 'selfOnly' => true,
                'with' => [$emp], 'search' => ['title', 'month'],
                'rules' => ['employee_id' => $employee, 'type' => 'required|in:bonus,deduction', 'title' => 'required|string|max:120', 'amount' => 'required|numeric|min:0|max:999999999', 'month' => 'required|date_format:Y-m'],
            ],
            'loans' => [
                'model' => Models\Loan::class, 'read' => self::ALL, 'write' => self::HR, 'own' => 'employee_id', 'selfOnly' => true, 'self' => true,
                'with' => [$emp], 'search' => ['reason', 'status'], 'defaults' => ['status' => 'pending'], 'lockedUnless' => 'pending',
                'rules' => ['employee_id' => $employee, 'amount' => 'required|numeric|min:1|max:999999999', 'installment' => 'required|numeric|min:1|lte:amount', 'reason' => 'nullable|string|max:250'],
            ],
            'expenses' => [
                'model' => Models\Expense::class, 'read' => self::ALL, 'write' => self::HR, 'own' => 'employee_id', 'self' => true,
                'with' => [$emp], 'search' => ['title', 'category', 'status'], 'defaults' => ['status' => 'pending'], 'lockedUnless' => 'pending',
                'rules' => ['employee_id' => $employee, 'title' => 'required|string|max:150', 'category' => 'required|in:travel,food,supplies,medical,other', 'amount' => 'required|numeric|min:1|max:999999999', 'date' => $date],
            ],
            'job-openings' => [
                'model' => Models\JobOpening::class, 'read' => self::LEAD, 'write' => self::HR, 'with' => ['department:id,name'], 'search' => ['title', 'status'],
                'rules' => ['title' => 'required|string|max:150', 'department_id' => 'nullable|exists:departments,id', 'vacancies' => 'required|integer|min:1', 'description' => 'nullable|string', 'status' => 'required|in:open,closed,on_hold', 'deadline' => 'nullable|date_format:Y-m-d'],
            ],
            'candidates' => [
                'model' => Models\Candidate::class, 'read' => self::HR, 'write' => self::HR, 'with' => ['jobOpening:id,title'], 'search' => ['name', 'email', 'stage'],
                'rules' => ['job_opening_id' => 'required|exists:job_openings,id', 'name' => 'required|string|max:120', 'email' => 'required|email', 'phone' => 'nullable|string|max:30', 'stage' => 'required|in:applied,screening,interview,offer,hired,rejected', 'rating' => 'nullable|integer|between:1,5', 'cv_text' => 'nullable|string|max:30000', 'notes' => 'nullable|string'],
            ],
            'performance-reviews' => [
                'model' => Models\PerformanceReview::class, 'read' => self::ALL, 'write' => self::LEAD, 'own' => 'employee_id', 'team' => true,
                'with' => [$emp, 'reviewer:id,name'], 'search' => ['period'], 'stamp' => 'reviewer_id',
                'rules' => ['employee_id' => $employee, 'period' => 'required|string|max:30', 'rating' => 'required|integer|between:1,5', 'strengths' => 'nullable|string', 'improvements' => 'nullable|string', 'goals' => 'nullable|string'],
            ],
            'assets' => [
                'model' => Models\Asset::class, 'read' => self::ALL, 'write' => self::HR, 'own' => 'employee_id', 'with' => [$emp], 'search' => ['name', 'tag', 'status'],
                'rules' => ['name' => 'required|string|max:120', 'tag' => 'required|string|max:40|unique:assets,tag,{id}', 'category' => 'nullable|string|max:40', 'employee_id' => 'nullable|exists:employees,id', 'status' => 'required|in:available,assigned,repair,retired', 'assigned_date' => 'nullable|date_format:Y-m-d'],
            ],
            'announcements' => [
                'model' => Models\Announcement::class, 'read' => self::ALL, 'write' => self::HR, 'search' => ['title'],
                'rules' => ['title' => 'required|string|max:150', 'body' => 'required|string'],
            ],
        ];

        abort_unless(isset($map[$name]), 404);

        return $map[$name];
    }

    /** Undo a resignation/termination that is deleted again. */
    public static function reinstate(int $employeeId, string $type): void
    {
        $e = Employee::find($employeeId);
        if ($e && $e->quit_type === $type) {
            $e->update(['exit_date' => null, 'quit_type' => null, 'status' => 'active']);
            $e->user?->update(['is_active' => true]);
        }
    }
}
