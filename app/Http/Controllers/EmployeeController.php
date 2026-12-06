<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    private const WITH = ['branch:id,name', 'section:id,name', 'line:id,name', 'grade:id,name', 'employeeType:id,name', 'salarySection:id,name', 'department:id,name', 'designation:id,title', 'shift:id,name', 'manager:id,name'];

    public function index(Request $request)
    {
        $term = $request->query('search');
        $page = Employee::with(self::WITH)
            ->when($term, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$term%")
                ->orWhere('code', 'like', "%$term%")->orWhere('email', 'like', "%$term%")))
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('department_id'), fn ($q, $v) => $q->where('department_id', $v))
            ->when($request->query('branch_id'), fn ($q, $v) => $q->where('branch_id', $v))
            ->when($request->query('section_id'), fn ($q, $v) => $q->where('section_id', $v))
            ->orderBy('code')->paginate($this->perPage($request));
        $page->getCollection()->transform(fn ($e) => $this->present($e, $request->user()));

        return $page;
    }

    public function show(Request $request, Employee $employee)
    {
        return $this->present($employee->load(self::WITH), $request->user());
    }

    public function store(Request $request)
    {
        $data = $this->data($request, null);
        $password = $request->validate(['password' => 'nullable|string|min:8'])['password'] ?? null;

        $employee = DB::transaction(function () use ($data, $password) {
            if ($password) {
                abort_if(User::where('email', $data['email'])->exists(), 422, 'A login with this email already exists.');
                $data['user_id'] = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $password, 'role' => 'employee'])->id;
            }

            return Employee::create($data);
        });
        Audit::log('employee.create', $employee->code);

        return response()->json($employee, 201);
    }

    public function update(Request $request, Employee $employee)
    {
        $data = $this->data($request, $employee);
        $user = $employee->user;
        // HR must not be able to take over an administrator by changing the linked email.
        abort_if($user?->role === 'admin' && $request->user()->role !== 'admin', 403, 'Only an admin can edit this profile.');

        DB::transaction(function () use ($employee, $data, $user) {
            $employee->update($data);
            if ($user) {
                abort_if(User::where('email', $data['email'])->whereKeyNot($user->id)->exists(), 422, 'Another login uses this email.');
                $changes = ['name' => $data['name'], 'email' => $data['email']];
                if ($data['status'] === 'terminated' && $user->role !== 'admin') {
                    $changes['is_active'] = false;
                    ApiToken::where('user_id', $user->id)->delete();
                }
                $user->update($changes);
            }
        });
        Audit::log('employee.update', $employee->code);

        return $employee;
    }

    private function present(Employee $e, User $viewer): array
    {
        if (! $viewer->isHr() && $viewer->employeeId() !== $e->id) {
            $e->makeHidden(Employee::SENSITIVE);
        }

        return $e->toArray();
    }

    private function data(Request $request, ?Employee $e): array
    {
        $money = 'required|numeric|min:0|max:99999999';

        return $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('employees')->ignore($e)],
            'name' => 'required|string|max:120',
            'email' => ['required', 'email', Rule::unique('employees')->ignore($e)],
            'phone' => 'nullable|string|max:30',
            'gender' => 'nullable|in:male,female,other',
            'date_of_birth' => 'nullable|date_format:Y-m-d',
            'join_date' => 'required|date_format:Y-m-d',
            'exit_date' => 'nullable|date_format:Y-m-d|after_or_equal:join_date|required_if:status,terminated',
            'department_id' => 'nullable|exists:departments,id',
            'designation_id' => 'nullable|exists:designations,id',
            'shift_id' => 'nullable|exists:shifts,id',
            'manager_id' => ['nullable', 'exists:employees,id', Rule::notIn(array_filter([$e?->id]))],
            'status' => 'required|in:active,inactive,terminated',
            'employment_type' => 'required|in:permanent,probation,contract,intern',
            'nid' => 'nullable|string|max:40',
            'address' => 'nullable|string',
            'bank_name' => 'nullable|string|max:120',
            'bank_account' => 'nullable|string|max:50',
            'basic_salary' => $money,
            'house_rent' => $money,
            'medical_allowance' => $money,
            'transport_allowance' => $money,
            'other_allowance' => $money,
            'pf_percent' => 'required|numeric|between:0,100',
            'tax_enabled' => 'required|boolean',
            'branch_id' => 'nullable|exists:branches,id',
            'section_id' => 'nullable|exists:sections,id',
            'line_id' => 'nullable|exists:lines,id',
            'grade_id' => 'nullable|exists:grades,id',
            'employee_type_id' => 'nullable|exists:employee_types,id',
            'salary_section_id' => 'nullable|exists:salary_sections,id',
            'salary_held_up' => 'required|boolean',
            'overtime_enabled' => 'required|boolean',
            'father_name' => 'nullable|string|max:120', 'mother_name' => 'nullable|string|max:120',
            'blood_group' => 'nullable|string|max:10', 'marital_status' => 'nullable|in:single,married,divorced,widowed',
            'spouse_name' => 'nullable|string|max:120', 'religion' => 'nullable|string|max:60',
            'emergency_contact_name' => 'nullable|string|max:120', 'emergency_contact_phone' => 'nullable|string|max:30',
            'highest_education' => 'nullable|string|max:120', 'permanent_address' => 'nullable|string',
        ]);
    }
}
