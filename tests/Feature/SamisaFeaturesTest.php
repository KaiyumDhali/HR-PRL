<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\FormulaEvaluator;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SamisaFeaturesTest extends TestCase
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

        return $this->withToken($this->postJson('/api/login', compact('email', 'password'))->assertOk()->json('token'));
    }

    private function emp(string $code): Employee
    {
        return Employee::where('code', $code)->firstOrFail();
    }

    private function slip(array $run, Employee $e): ?array
    {
        return collect($this->loginAs('hr@example.com')->getJson("/api/payroll/{$run['id']}")->json('payslips'))->firstWhere('employee_id', $e->id);
    }

    public function test_formula_evaluator_is_safe(): void
    {
        $f = new FormulaEvaluator;
        $this->assertSame(450.0, $f->evaluate('{Basic Salary}*0.1+(50)', ['Basic Salary' => 4000]));
        $this->assertFalse($f->isValid('system("ls")', ['Basic Salary' => 1]));
        $this->assertFalse($f->isValid('1/0', []));
        $this->assertFalse($f->isValid('{Nope}*2', ['Basic Salary' => 1]));
    }

    public function test_three_step_leave_approval(): void
    {
        Settings::set(['leave_flow' => ['manager', 'hr', 'admin']]);
        $type = LeaveType::where('name', 'Casual Leave')->first();
        $leave = $this->loginAs('employee@example.com')->postJson('/api/leaves', ['leave_type_id' => $type->id, 'from_date' => '2026-12-14', 'to_date' => '2026-12-14'])->assertCreated()->json();

        $manager = $this->loginAs('manager@example.com');
        $manager->postJson("/api/leaves/{$leave['id']}/decide", ['status' => 'approved'])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('stage', 1);
        $manager->postJson("/api/leaves/{$leave['id']}/decide", ['status' => 'approved'])->assertForbidden();
        $this->loginAs('hr@example.com')->postJson("/api/leaves/{$leave['id']}/decide", ['status' => 'approved'])->assertJsonPath('stage', 2);
        $this->loginAs('hr@example.com')->postJson("/api/leaves/{$leave['id']}/decide", ['status' => 'approved'])->assertForbidden();
        $this->loginAs('admin@example.com', 'secret-pass')->postJson("/api/leaves/{$leave['id']}/decide", ['status' => 'approved'])->assertJsonPath('status', 'approved');
    }

    public function test_late_policy_overtime_and_pay_heads_flow_into_payroll(): void
    {
        $e = $this->emp('E003');
        $e->update(['overtime_enabled' => true]);
        $hr = $this->loginAs('hr@example.com');

        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'] as $d) {
            $hr->postJson('/api/attendance', ['employee_id' => $e->id, 'date' => $d, 'status' => 'present', 'check_in' => '09:30', 'check_out' => '19:00'])->assertSuccessful();
        }
        $row = collect($hr->getJson('/api/late-leave?month=2026-11')->assertOk()->json())->firstWhere('employee_id', $e->id);
        $this->assertSame(4, $row['counted_days']);
        $this->assertSame(1, $row['days_to_deduct']);
        $this->assertSame('Casual Leave', $row['suggestion'][0]['type']);

        $hr->postJson('/api/late-leave/apply', ['month' => '2026-11', 'employee_id' => $e->id, 'deductions' => [['type' => 'Salary', 'days' => 1]]])->assertOk();
        $hr->postJson('/api/late-leave/apply', ['month' => '2026-11', 'employee_id' => $e->id, 'deductions' => [['type' => 'Casual Leave', 'days' => 1]]])->assertOk();
        $casual = collect($hr->getJson("/api/leaves/balances?employee_id={$e->id}&year=2026")->json())->firstWhere('name', 'Casual Leave');
        $this->assertSame(9, $casual['remaining']);
        $hr->postJson('/api/late-leave/apply', ['month' => '2026-11', 'employee_id' => $e->id, 'deductions' => [['type' => 'Salary', 'days' => 1]]])->assertOk();

        $hr->postJson('/api/overtime/generate', ['month' => '2026-11'])->assertOk();
        $entries = $hr->getJson('/api/overtime?month=2026-11')->json('entries');
        $this->assertCount(4, $entries);
        $this->assertSame(60, $entries[0]['minutes']);
        $this->assertSame('draft', $entries[0]['status']);
        $first = $this->slip($hr->postJson('/api/payroll/generate', ['month' => '2026-11'])->json(), $e);
        $this->assertEquals(0, $first['overtime']);
        $this->assertGreaterThan(0, $first['late_deduction']);

        $hr->postJson('/api/overtime/status', ['ids' => collect($entries)->pluck('id')->all(), 'status' => 'approved'])->assertOk();
        $headId = $hr->postJson('/api/pay-heads', ['name' => 'Attendance Bonus', 'type' => 'income', 'formula' => '{Basic Salary}*0.1', 'requires_full_attendance' => true, 'is_active' => true])->assertCreated()->json('id');
        $hr->postJson('/api/pay-heads', ['name' => 'Bad', 'type' => 'income', 'formula' => 'system(1)', 'requires_full_attendance' => false, 'is_active' => true])->assertStatus(422);
        $hr->postJson('/api/employee-pay-heads', ['employee_id' => $e->id, 'pay_head_id' => $headId, 'effective_date' => '2026-01-01'])->assertCreated();

        $second = $this->slip($hr->postJson('/api/payroll/generate', ['month' => '2026-11'])->json(), $e);
        $this->assertEqualsWithDelta(4 * 45000 / 208 * 2, $second['overtime'], 0.05);
        $this->assertEquals(4500, $second['head_income']);

        $hr->postJson('/api/attendance', ['employee_id' => $e->id, 'date' => '2026-11-08', 'status' => 'absent'])->assertSuccessful();
        $third = $this->slip($hr->postJson('/api/payroll/generate', ['month' => '2026-11'])->json(), $e);
        $this->assertEquals(0, $third['head_income']);

        $run = $hr->postJson('/api/payroll/generate', ['month' => '2026-11'])->json();
        $hr->postJson("/api/payroll/{$run['id']}/approve")->assertOk();
        $hr->postJson('/api/overtime/generate', ['month' => '2026-11'])->assertStatus(422);
    }

    public function test_attendance_request_excuses_lateness(): void
    {
        $me = $this->loginAs('employee@example.com');
        $me->postJson('/api/attendance/check-in')->assertSuccessful()->assertJsonPath('status', 'late');
        $req = $me->postJson('/api/attendance-requests', ['date' => '2026-12-03', 'type' => 'delay_in'])->assertCreated()->json();
        $me->postJson("/api/attendance-requests/{$req['id']}/decide", ['status' => 'approved'])->assertForbidden();
        $this->loginAs('manager@example.com')->postJson("/api/attendance-requests/{$req['id']}/decide", ['status' => 'approved'])->assertOk();
        $row = $this->loginAs('hr@example.com')->getJson('/api/attendance?date=2026-12-03')->json('data.0');
        $this->assertSame('present', $row['status']);
        $this->assertSame(0, $row['late_minutes']);
    }

    public function test_promotion_termination_and_masters(): void
    {
        $hr = $this->loginAs('hr@example.com');
        $branch = $hr->postJson('/api/branches', ['name' => 'Head Office'])->assertCreated()->json();
        $hr->postJson('/api/branches', ['name' => 'Head Office'])->assertStatus(422);
        $this->loginAs('employee@example.com')->postJson('/api/branches', ['name' => 'X'])->assertForbidden();

        $e = $this->emp('E004');
        $hr = $this->loginAs('hr@example.com');
        $hr->postJson('/api/promotions', ['employee_id' => $e->id, 'branch_id' => $branch['id'], 'effective_date' => '2026-12-01'])->assertCreated();
        $this->assertSame($branch['id'], $e->fresh()->branch_id);

        $term = $hr->postJson('/api/terminations', ['employee_id' => $e->id, 'termination_date' => '2026-12-01'])->assertCreated()->json();
        $this->assertSame('terminated', $e->fresh()->status);
        $this->flushHeaders();
        $this->postJson('/api/login', ['email' => 'tanvir@example.com', 'password' => 'demo-password'])->assertStatus(422);
        $this->loginAs('hr@example.com')->deleteJson("/api/terminations/{$term['id']}")->assertNoContent();
        $this->assertSame('active', $e->fresh()->status);
        $this->loginAs('tanvir@example.com');
    }

    public function test_entitlements_held_salary_holiday_ranges_and_reports(): void
    {
        $hr = $this->loginAs('hr@example.com');
        $casual = LeaveType::where('name', 'Casual Leave')->first();
        $hr->postJson('/api/leave-entitlements', ['year' => 2026, 'leave_type_id' => $casual->id, 'days' => 20, 'department_id' => $this->emp('E003')->department_id])->assertOk();
        $b = collect($hr->getJson("/api/leaves/balances?employee_id={$this->emp('E003')->id}&year=2026")->json())->firstWhere('name', 'Casual Leave');
        $this->assertEquals(20, $b['entitled']);

        $hr->postJson('/api/holidays', ['name' => 'Eid', 'date' => '2026-12-14', 'end_date' => '2026-12-17', 'type' => 'public'])->assertCreated();
        $this->loginAs('employee@example.com')->postJson('/api/leaves', ['leave_type_id' => $casual->id, 'from_date' => '2026-12-14', 'to_date' => '2026-12-17'])->assertStatus(422);

        $this->emp('E005')->update(['salary_held_up' => true]);
        $hr = $this->loginAs('hr@example.com');
        $run = $hr->postJson('/api/payroll/generate', ['month' => '2026-11'])->assertSuccessful()->json();
        $this->assertNull($this->slip($run, $this->emp('E005')));

        foreach (['reports/daily?date=2026-12-03', 'reports/time-card?month=2026-11', 'reports/leave?year=2026', 'sections', 'lines', 'grades', 'employee-types', 'salary-sections', 'meetings', 'educations', 'job-histories', 'job-responsibilities', 'promotions', 'resignations', 'pay-heads', 'employee-pay-heads', 'leave-entitlements', 'attendance-requests'] as $path) {
            $hr->getJson("/api/$path")->assertOk();
        }
        $this->loginAs('employee@example.com')->getJson('/api/pay-heads')->assertForbidden();
    }
}
