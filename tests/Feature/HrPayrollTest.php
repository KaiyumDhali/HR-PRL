<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\LeaveType;
use App\Models\Loan;
use App\Models\User;
use App\Services\PayrollService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HrPayrollTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
        config(['services.seed.demo' => true, 'services.seed.admin_password' => 'secret-pass']);
        $this->seed();
    }

    private function loginAs(string $email, string $password = 'demo-password'): static
    {
        $this->flushHeaders();
        $token = $this->postJson('/api/login', compact('email', 'password'))->assertOk()->json('token');

        return $this->withToken($token);
    }

    private function emp(string $code): Employee
    {
        return Employee::where('code', $code)->firstOrFail();
    }

    public function test_guests_are_rejected(): void
    {
        $this->getJson('/api/employees')->assertUnauthorized();
        $this->getJson('/api/employees/99999')->assertUnauthorized();
        $this->postJson('/api/login', ['email' => 'hr@example.com', 'password' => 'nope'])->assertStatus(422);
    }

    public function test_employee_cannot_see_others_salary_or_use_hr_features(): void
    {
        $me = $this->loginAs('employee@example.com');
        $rows = collect($me->getJson('/api/employees')->assertOk()->json('data'));
        $this->assertArrayNotHasKey('basic_salary', $rows->firstWhere('code', 'E006'));
        $this->assertArrayHasKey('basic_salary', $rows->firstWhere('code', 'E003'));
        $me->getJson('/api/payroll')->assertForbidden();
        $me->getJson('/api/users')->assertForbidden();
        $me->getJson('/api/candidates')->assertForbidden();
        $me->postJson('/api/departments', ['name' => 'X'])->assertForbidden();
    }

    public function test_leave_flow_and_authorisation(): void
    {
        $type = LeaveType::where('name', 'Casual Leave')->first();
        // Thu 10 Dec to Sun 13 Dec spans one Friday.
        $leave = $this->loginAs('employee@example.com')->postJson('/api/leaves', [
            'leave_type_id' => $type->id, 'from_date' => '2026-12-10', 'to_date' => '2026-12-13',
        ])->assertCreated()->assertJsonPath('days', 3)->json();

        $this->postJson('/api/leaves', ['leave_type_id' => $type->id, 'from_date' => '2026-12-13', 'to_date' => '2026-12-14'])->assertStatus(422);
        $this->postJson("/api/leaves/{$leave['id']}/decide", ['status' => 'approved'])->assertForbidden();
        $this->loginAs('manager@example.com')->postJson("/api/leaves/{$leave['id']}/decide", ['status' => 'approved'])->assertOk();
    }

    public function test_self_service_expense_is_forced_to_own_pending(): void
    {
        $this->loginAs('employee@example.com')->postJson('/api/expenses', [
            'employee_id' => $this->emp('E006')->id, 'status' => 'approved', 'title' => 'Taxi',
            'category' => 'travel', 'amount' => 500, 'date' => '2026-12-01',
        ])->assertCreated()->assertJsonPath('employee_id', $this->emp('E003')->id)->assertJsonPath('status', 'pending');
    }

    public function test_check_in_and_out(): void
    {
        $this->loginAs('employee@example.com')->postJson('/api/attendance/check-in')->assertSuccessful()->assertJsonPath('status', 'late');
        $this->postJson('/api/attendance/check-in')->assertStatus(422);
        $this->travelTo('2026-12-03 20:00:00');
        $this->postJson('/api/attendance/check-out')->assertOk()->assertJsonPath('overtime_minutes', 60);
    }

    public function test_payroll_cycle_deducts_absence_and_loan_once_and_reimburses(): void
    {
        $e = $this->emp('E003');
        $loan = Loan::create(['employee_id' => $e->id, 'amount' => 8000, 'installment' => 5000, 'status' => 'approved']);
        $expense = Expense::create(['employee_id' => $e->id, 'title' => 'T', 'category' => 'travel', 'amount' => 700, 'date' => '2026-10-02', 'status' => 'approved']);
        $hr = $this->loginAs('hr@example.com');
        $hr->postJson('/api/attendance', ['employee_id' => $e->id, 'date' => '2026-10-05', 'status' => 'absent'])->assertSuccessful();

        $oct = $hr->postJson('/api/payroll/generate', ['month' => '2026-10'])->assertSuccessful()->json();
        $hr->postJson('/api/payroll/generate', ['month' => '2026-10'])->assertSuccessful();
        $slip = collect($hr->getJson("/api/payroll/{$oct['id']}")->json('payslips'))->firstWhere('employee_id', $e->id);
        $this->assertSame(5000.0, (float) $slip['loan_deduction']);
        $this->assertSame(700.0, (float) $slip['reimbursement']);
        $this->assertGreaterThan(0, $slip['absence_deduction']);
        $this->assertEqualsWithDelta($slip['gross'] - $slip['total_deductions'], $slip['net'], 0.01);

        $nov = $hr->postJson('/api/payroll/generate', ['month' => '2026-11'])->assertSuccessful()->json();
        $next = collect($hr->getJson("/api/payroll/{$nov['id']}")->json('payslips'))->firstWhere('employee_id', $e->id);
        $this->assertSame(3000.0, (float) $next['loan_deduction']);
        $this->assertSame(0.0, (float) $next['reimbursement']);

        $hr->postJson("/api/payroll/{$oct['id']}/pay")->assertStatus(422);
        $hr->postJson("/api/payroll/{$oct['id']}/approve")->assertOk();
        $hr->postJson("/api/payroll/{$oct['id']}/pay")->assertOk();
        $hr->postJson('/api/payroll/generate', ['month' => '2026-10'])->assertStatus(422);
        $this->assertSame(5000.0, $loan->fresh()->paid);
        $this->assertSame('reimbursed', $expense->fresh()->status);
        $hr->get("/api/payroll/{$oct['id']}/export")->assertOk();
        $other = collect($hr->getJson("/api/payroll/{$oct['id']}")->json('payslips'))->firstWhere('employee_id', $this->emp('E006')->id);

        $me = $this->loginAs('employee@example.com');
        $me->getJson('/api/payslips')->assertOk()->assertJsonCount(1, 'data');
        $me->getJson("/api/payslips/{$other['id']}")->assertForbidden();
    }

    public function test_tax_slabs(): void
    {
        $service = app(PayrollService::class);
        $s = Settings::all();
        $this->assertSame(0.0, (float) $service->annualTax(500000, false, $s));
        // 1,500,000 - 500,000 exempt - 400,000 free = 600,000 => 30,000 + 45,000
        $this->assertEqualsWithDelta(75000, $service->annualTax(1500000, false, $s), 1);
    }

    public function test_ai_actions_need_confirmation(): void
    {
        config(['services.anthropic.key' => 'test']);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'propose_announcement', 'input' => ['title' => 'Eid', 'body' => 'Holiday']]]])
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Please confirm.']]])]);

        $res = $this->loginAs('hr@example.com')->postJson('/api/ai/chat', ['messages' => [['role' => 'user', 'content' => 'announce']]])->assertOk()->json();
        $this->assertDatabaseMissing('announcements', ['title' => 'Eid']);
        $id = $res['actions'][0]['id'];
        $this->loginAs('employee@example.com')->postJson("/api/ai/actions/$id/confirm")->assertNotFound();
        $this->loginAs('hr@example.com')->postJson("/api/ai/actions/$id/confirm")->assertOk();
        $this->assertDatabaseHas('announcements', ['title' => 'Eid']);
    }

    public function test_ai_reports_when_not_configured_and_every_list_loads(): void
    {
        config(['services.anthropic.key' => null]);
        $admin = $this->loginAs('admin@example.com', 'secret-pass');
        $admin->postJson('/api/ai/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]])->assertStatus(503);
        foreach (['dashboard', 'employees', 'departments', 'designations', 'shifts', 'leave-types', 'leaves', 'loans?status=pending', 'expenses', 'assets', 'job-openings', 'candidates', 'performance-reviews', 'announcements', 'audit-logs', 'settings', 'users', 'attendance', 'payroll', 'payslips', 'reports/attendance?month=2026-12', 'reports/headcount', 'reports/payroll', 'documents', 'salary-adjustments', 'holidays'] as $path) {
            $admin->getJson("/api/$path")->assertOk();
        }
        $user = User::where('email', 'employee@example.com')->first();
        $admin->putJson("/api/users/{$user->id}", ['name' => $user->name, 'email' => $user->email, 'role' => 'employee', 'is_active' => false])->assertOk();
        $this->flushHeaders();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'demo-password'])->assertStatus(422);
    }
}
