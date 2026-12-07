<?php

namespace Database\Seeders;

use App\Models\Announcement;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $password = config('services.seed.admin_password') ?: Str::password(14, symbols: false);
        $admin = User::firstOrCreate(
            ['email' => config('services.seed.admin_email')],
            ['name' => 'Administrator', 'password' => $password, 'role' => 'admin'],
        );
        if ($admin->wasRecentlyCreated) {
            $this->command?->warn("Admin login: {$admin->email} / $password (change it after first sign-in)");
        }

        foreach ([['Casual Leave', 10, true], ['Sick Leave', 14, true], ['Earned Leave', 16, true], ['Unpaid Leave', 30, false]] as [$name, $days, $paid]) {
            LeaveType::firstOrCreate(['name' => $name], ['days_per_year' => $days, 'is_paid' => $paid]);
        }
        $this->call(ChartOfAccountsSeeder::class);
        $shift = Shift::firstOrCreate(['name' => 'General'], ['start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 15]);

        if (! config('services.seed.demo')) {
            return;
        }

        $departments = [];
        foreach (['Human Resources' => 'HR', 'Engineering' => 'ENG', 'Accounts' => 'ACC', 'Sales' => 'SAL'] as $name => $code) {
            $departments[$code] = Department::firstOrCreate(['name' => $name], ['code' => $code]);
        }
        $people = [
            // code, name, email, role, dept, title, basic, gender, manager code
            ['E001', 'Nusrat Jahan', 'hr@example.com', 'hr', 'HR', 'HR Manager', 60000, 'female', null],
            ['E002', 'Rafiq Ahmed', 'manager@example.com', 'manager', 'ENG', 'Engineering Manager', 90000, 'male', null],
            ['E003', 'Sadia Islam', 'employee@example.com', 'employee', 'ENG', 'Software Engineer', 45000, 'female', 'E002'],
            ['E004', 'Tanvir Hasan', 'tanvir@example.com', 'employee', 'ENG', 'Software Engineer', 40000, 'male', 'E002'],
            ['E005', 'Mim Akter', 'mim@example.com', 'employee', 'ACC', 'Accountant', 35000, 'female', null],
            ['E006', 'Arif Hossain', 'arif@example.com', 'employee', 'SAL', 'Sales Executive', 25000, 'male', null],
        ];
        foreach ($people as [$code, $name, $email, $role, $dept, $title, $basic, $gender, $managerCode]) {
            $user = User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => 'demo-password', 'role' => $role]);
            $designation = Designation::firstOrCreate(['title' => $title, 'department_id' => $departments[$dept]->id]);
            Employee::firstOrCreate(['code' => $code], [
                'user_id' => $user->id, 'name' => $name, 'email' => $email, 'gender' => $gender, 'join_date' => '2025-01-01',
                'department_id' => $departments[$dept]->id, 'designation_id' => $designation->id, 'shift_id' => $shift->id,
                'manager_id' => $managerCode ? Employee::where('code', $managerCode)->value('id') : null,
                'basic_salary' => $basic, 'house_rent' => $basic * 0.5, 'medical_allowance' => $basic * 0.1,
                'transport_allowance' => 2500, 'pf_percent' => 10,
            ]);
        }
        Announcement::firstOrCreate(['title' => 'Welcome'], ['body' => 'Welcome to the new HR & Payroll system.']);
        $this->command?->warn('Demo logins (password: demo-password): hr@, manager@, employee@example.com');
    }
}
