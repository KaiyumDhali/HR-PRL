<?php

namespace App\Support;

use App\Models;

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

        $map = [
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
                'rules' => ['name' => 'required|string|max:80', 'start_time' => 'required|date_format:H:i', 'end_time' => 'required|date_format:H:i', 'grace_minutes' => 'required|integer|min:0|max:240'],
            ],
            'holidays' => [
                'model' => Models\Holiday::class, 'read' => self::ALL, 'write' => self::HR, 'search' => ['name', 'date'], 'order' => 'date',
                'rules' => ['name' => 'required|string|max:120', 'date' => $date.'|unique:holidays,date,{id}', 'type' => 'required|in:public,festival,company'],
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
}
