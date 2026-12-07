<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiftTest extends TestCase
{
    use RefreshDatabase;

    private $api;
    private array $cust;
    private int $unit;
    private int $wh;
    private int $part;
    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.seed.demo' => false, 'services.seed.admin_password' => 'secret-pass']);
        $this->seed();
        User::create(['name' => 'Acc', 'email' => 'acc@example.com', 'password' => 'pw-pass-123', 'role' => 'accountant']);
        $this->api = $this->withToken($this->postJson('/api/login', ['email' => 'acc@example.com', 'password' => 'pw-pass-123'])->json('token'));
        $this->cash = Account::where('name', 'Cash')->value('id');
        $this->cust = $this->api->postJson('/api/accounting/parties', ['kind' => 'customer', 'name' => 'Tower Ltd'])->json();
        $this->unit = $this->api->postJson('/api/lift/units', ['party_id' => $this->cust['id'], 'site_name' => 'Tower A', 'lift_code' => 'L-1'])->assertCreated()->json('id');
        $this->wh = $this->api->postJson('/api/warehouses', ['name' => 'Main'])->json('id');
        $sup = $this->api->postJson('/api/accounting/parties', ['kind' => 'supplier', 'name' => 'S'])->json();
        $this->part = $this->api->postJson('/api/trade/products', ['code' => 'RL', 'name' => 'Relay'])->json('id');
        $this->api->postJson('/api/trade/purchases', ['date' => '2026-01-01', 'party_id' => $sup['id'], 'warehouse_id' => $this->wh, 'lines' => [['product_id' => $this->part, 'qty' => 10, 'rate' => 50]]])->assertCreated();
    }

    private function contract(array $over = [])
    {
        return $this->api->postJson('/api/lift/contracts', $over + ['party_id' => $this->cust['id'], 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'billing_cycle' => 'quarterly',
            'fee_per_cycle' => 3000, 'visits_per_year' => 4, 'unit_ids' => [$this->unit]]);
    }

    private function bs(): float
    {
        return $this->api->getJson('/api/accounting/reports/balance-sheet?as_on=2026-12-31')->json('difference');
    }

    public function test_contract_schedule_billing_prorating_and_cancel(): void
    {
        $c = $this->contract()->assertCreated()->assertJsonPath('contract_no', 'AMC000001')->json();
        $this->assertCount(4, $this->api->getJson('/api/lift/jobs?per_page=50')->json('data'));
        $this->contract()->assertStatus(422); // same lift, same period

        $b1 = $this->api->postJson("/api/lift/contracts/{$c['id']}/bill", ['bill_date' => '2026-01-01'])->assertCreated()->json();
        $this->assertEquals(3000, $b1['total_amount']);
        $this->assertEquals('2026-03-31', $b1['period_to']);
        $b2 = $this->api->postJson("/api/lift/contracts/{$c['id']}/bill", ['bill_date' => '2026-04-01'])->assertCreated()->json();
        $this->api->postJson("/api/lift/bills/{$b1['id']}/cancel")->assertStatus(422); // not the latest
        $this->api->postJson("/api/lift/bills/{$b2['id']}/cancel")->assertOk();
        $this->assertEquals('2026-04-01', $this->api->getJson("/api/lift/contracts/{$c['id']}")->json('next_bill_date'));
        $this->assertEquals(3000, $this->api->getJson('/api/accounting/reports/outstanding/customer?as_on=2026-12-31')->json('total'));
        $this->assertEquals(0, $this->bs());

        $this->api->postJson("/api/lift/contracts/{$c['id']}/cancel")->assertOk();
        $this->assertCount(0, $this->api->getJson('/api/lift/jobs?status=scheduled')->json('data'));
        $this->api->postJson("/api/lift/contracts/{$c['id']}/bill", ['bill_date' => '2026-04-01'])->assertStatus(422);
    }

    public function test_last_period_is_prorated(): void
    {
        $c = $this->contract(['end_date' => '2026-02-14', 'billing_cycle' => 'monthly', 'fee_per_cycle' => 2800, 'visits_per_year' => 0])->assertCreated()->json();
        $this->api->postJson("/api/lift/contracts/{$c['id']}/bill", ['bill_date' => '2026-01-01'])->assertCreated()->assertJsonPath('total_amount', 2800);
        $this->api->postJson("/api/lift/contracts/{$c['id']}/bill", ['bill_date' => '2026-02-01'])->assertCreated()->assertJsonPath('total_amount', 1400); // 14 of 28 days
        $this->api->postJson("/api/lift/contracts/{$c['id']}/bill", ['bill_date' => '2026-03-01'])->assertStatus(422); // all billed
    }

    public function test_job_with_parts_bill_and_payments(): void
    {
        $job = $this->api->postJson('/api/lift/jobs', ['lift_unit_id' => $this->unit, 'job_type' => 'repair', 'scheduled_date' => '2026-05-01', 'problem' => 'Door stuck'])->assertCreated()->json();
        $this->api->postJson("/api/lift/jobs/{$job['id']}/complete", ['completed_date' => '2026-05-02', 'is_billable' => true, 'service_charge' => 500,
            'parts' => [['product_id' => $this->part, 'warehouse_id' => $this->wh, 'quantity' => 11, 'unit_price' => 120]]])->assertStatus(422); // only 10 in stock
        $this->assertEquals(10, Product::find($this->part)->stock_qty);

        $done = $this->api->postJson("/api/lift/jobs/{$job['id']}/complete", ['completed_date' => '2026-05-02', 'is_billable' => true, 'service_charge' => 500,
            'parts' => [['product_id' => $this->part, 'warehouse_id' => $this->wh, 'quantity' => 2, 'unit_price' => 120]]])->assertOk()->json();
        $this->assertEquals(240, $done['parts_total']);
        $this->assertEquals(8, Product::find($this->part)->stock_qty);
        $this->api->postJson("/api/lift/jobs/{$job['id']}/complete", ['completed_date' => '2026-05-02'])->assertStatus(422);

        $this->api->postJson("/api/lift/jobs/{$job['id']}/bill", ['bill_date' => '2026-05-03', 'discount' => 9999])->assertStatus(422);
        $bill = $this->api->postJson("/api/lift/jobs/{$job['id']}/bill", ['bill_date' => '2026-05-03', 'discount' => 40])->assertCreated()->json();
        $this->assertEquals(700, $bill['total_amount']);
        $this->api->postJson("/api/lift/jobs/{$job['id']}/bill", ['bill_date' => '2026-05-03'])->assertStatus(422); // once

        $this->api->postJson("/api/lift/bills/{$bill['id']}/pay", ['amount' => 800, 'cash_account_id' => $this->cash, 'date' => '2026-05-04'])->assertStatus(422);
        $this->api->postJson("/api/lift/bills/{$bill['id']}/pay", ['amount' => 300, 'cash_account_id' => $this->cash, 'date' => '2026-05-04'])->assertCreated();
        $this->assertEquals('partial', $this->api->getJson("/api/lift/bills/{$bill['id']}")->json('status'));
        $this->api->postJson("/api/lift/bills/{$bill['id']}/cancel")->assertStatus(422); // has a payment
        $this->api->postJson("/api/lift/bills/{$bill['id']}/pay", ['amount' => 400, 'cash_account_id' => $this->cash, 'date' => '2026-05-05'])->assertCreated();
        $this->assertEquals('paid', $this->api->getJson("/api/lift/bills/{$bill['id']}")->json('status'));
        $this->assertEquals(0, $this->bs());
        // Income 700, cost of parts 2 x 50.
        $this->assertEquals(600, $this->api->getJson('/api/accounting/reports/profit-loss?from=2026-05-01&to=2026-05-31')->json('net_profit'));
        $this->assertEquals(0, $this->api->getJson('/api/lift/dashboard')->json('unbilled_jobs'));
    }

    public function test_non_billable_job_uses_parts_at_cost_and_access(): void
    {
        $job = $this->api->postJson('/api/lift/jobs', ['lift_unit_id' => $this->unit, 'job_type' => 'amc_visit', 'scheduled_date' => '2026-06-01'])->json();
        $this->api->postJson("/api/lift/jobs/{$job['id']}/complete", ['completed_date' => '2026-06-01', 'parts' => [['product_id' => $this->part, 'warehouse_id' => $this->wh, 'quantity' => 1]]])->assertOk();
        $this->api->postJson("/api/lift/jobs/{$job['id']}/bill", ['bill_date' => '2026-06-02'])->assertStatus(422); // not billable
        $this->assertEquals(-50, $this->api->getJson('/api/accounting/reports/profit-loss?from=2026-06-01&to=2026-06-30')->json('net_profit'));
        $this->assertEquals(0, $this->bs());
        $j2 = $this->api->postJson('/api/lift/jobs', ['lift_unit_id' => $this->unit, 'job_type' => 'repair', 'scheduled_date' => '2026-06-05'])->json();
        $this->api->postJson("/api/lift/jobs/{$j2['id']}/cancel")->assertOk();
        $this->api->postJson("/api/lift/jobs/{$j2['id']}/cancel")->assertStatus(422);

        User::create(['name' => 'HR', 'email' => 'hr@example.com', 'password' => 'pw-pass-123', 'role' => 'hr']);
        $this->flushHeaders();
        $t = $this->postJson('/api/login', ['email' => 'hr@example.com', 'password' => 'pw-pass-123'])->json('token');
        $this->withToken($t)->getJson('/api/lift/dashboard')->assertForbidden();
    }
}
