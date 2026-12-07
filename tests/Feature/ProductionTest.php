<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionTest extends TestCase
{
    use RefreshDatabase;

    private array $tokens = [];
    private int $wh;
    private int $fg;
    private int $m1;
    private int $m2;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.seed.demo' => false, 'services.seed.admin_password' => 'secret-pass', 'services.seed.admin_email' => 'admin@example.com']);
        $this->seed();
        User::create(['name' => 'Acc', 'email' => 'acc@example.com', 'password' => 'pw-pass-123', 'role' => 'accountant']);
        User::create(['name' => 'HR', 'email' => 'hr@example.com', 'password' => 'pw-pass-123', 'role' => 'hr']);
        foreach (['admin' => ['admin@example.com', 'secret-pass'], 'acc' => ['acc@example.com', 'pw-pass-123'], 'hr' => ['hr@example.com', 'pw-pass-123']] as $k => [$e, $p]) {
            $this->flushHeaders();
            $this->tokens[$k] = $this->postJson('/api/login', ['email' => $e, 'password' => $p])->assertOk()->json('token');
        }
        $api = $this->as('acc');
        $this->wh = $api->postJson('/api/warehouses', ['name' => 'Factory'])->json('id');
        $sup = $api->postJson('/api/accounting/parties', ['kind' => 'supplier', 'name' => 'Raw Co'])->json();
        $mk = fn ($code) => $this->as('acc')->postJson('/api/trade/products', ['code' => $code, 'name' => $code])->json('id');
        [$this->fg, $this->m1, $this->m2] = [$mk('FG'), $mk('M1'), $mk('M2')];
        $this->as('acc')->postJson('/api/trade/purchases', ['date' => '2026-12-01', 'party_id' => $sup['id'], 'warehouse_id' => $this->wh, 'lines' => [
            ['product_id' => $this->m1, 'qty' => 100, 'rate' => 10], ['product_id' => $this->m2, 'qty' => 50, 'rate' => 20]]])->assertCreated();
        $this->as('acc')->postJson('/api/production/boms', ['product_id' => $this->fg, 'quantity' => 10, 'lines' => [
            ['product_id' => $this->m1, 'quantity' => 20, 'kind' => 'consume'], ['product_id' => $this->m2, 'quantity' => 5, 'kind' => 'consume'], ['product_id' => $this->m1, 'quantity' => 1, 'kind' => 'wastage']]])->assertCreated();
    }

    private function as(string $who): static
    {
        $this->flushHeaders();

        return $this->withToken($this->tokens[$who]);
    }

    private function request(float $qty = 20)
    {
        return $this->as('acc')->postJson('/api/production/batches', ['date' => '2026-12-02', 'warehouse_id' => $this->wh, 'product_id' => $this->fg, 'planned_qty' => $qty]);
    }

    private function stock(int $id): array
    {
        $p = Product::find($id);

        return [$p->stock_qty, $p->stock_value];
    }

    private function pl(): float
    {
        return $this->as('acc')->getJson('/api/accounting/reports/profit-loss?from=2026-12-01&to=2026-12-31')->json('net_profit');
    }

    public function test_batch_flow_costs_stock_and_books(): void
    {
        $b = $this->request(20)->assertCreated()->assertJsonPath('batch_no', 'BAT000001')->json();
        $this->assertEquals([40, 10], collect($b['lines'])->pluck('qty')->all()); // recipe scaled 20/10
        $url = "/api/production/batches/{$b['id']}";
        $this->as('acc')->postJson("$url/complete", ['date' => '2026-12-03', 'produced_qty' => 20])->assertStatus(422); // not approved yet
        $this->as('acc')->postJson("$url/approve")->assertForbidden();
        $this->as('hr')->postJson("$url/approve")->assertForbidden();
        $this->as('admin')->postJson("$url/approve")->assertOk()->assertJsonPath('status', 'approved');

        $exp = Account::where('name', 'Salary Expense')->value('id');
        $this->as('acc')->postJson("$url/complete", ['date' => '2026-12-03', 'produced_qty' => 19, 'extra_cost' => 100])->assertStatus(422); // no cost account
        $done = $this->as('acc')->postJson("$url/complete", ['date' => '2026-12-03', 'produced_qty' => 19, 'extra_cost' => 100, 'extra_cost_account_id' => $exp])->assertOk()->json();
        $this->assertEquals(700, $done['total_cost']); // 40x10 + 10x20 + 100
        $this->assertEquals([19, 700], $this->stock($this->fg));
        $this->assertEquals([60, 600], $this->stock($this->m1));
        $this->assertEquals([40, 800], $this->stock($this->m2));
        $this->assertEquals(0, $this->as('acc')->getJson('/api/accounting/reports/balance-sheet?as_on=2026-12-31')->json('difference'));
        $this->assertEquals(100, $this->pl()); // extra cost moved from expense into inventory

        $sheet = $this->as('acc')->getJson("$url/cost-sheet")->assertOk()->json();
        $this->assertEquals(36.84, $sheet['unit_cost']);
        $this->as('acc')->postJson("$url/complete", ['date' => '2026-12-03', 'produced_qty' => 1])->assertStatus(422); // only once

        $this->as('acc')->postJson("$url/reverse")->assertOk()->assertJsonPath('status', 'reversed');
        $this->assertEquals([0, 0], $this->stock($this->fg));
        $this->assertEquals([100, 1000], $this->stock($this->m1));
        $this->assertEquals([50, 1000], $this->stock($this->m2));
        $this->assertEquals(0, $this->pl());
        $this->assertEquals(0, $this->as('acc')->getJson('/api/accounting/reports/balance-sheet?as_on=2026-12-31')->json('difference'));
    }

    public function test_not_enough_material_changes_nothing_and_reverse_needs_stock(): void
    {
        $big = $this->request(100)->assertCreated()->json(); // needs 200 of M1, only 100 held
        $this->as('admin')->postJson("/api/production/batches/{$big['id']}/approve")->assertOk();
        $this->as('acc')->postJson("/api/production/batches/{$big['id']}/complete", ['date' => '2026-12-03', 'produced_qty' => 100])->assertStatus(422);
        $this->assertEquals([100, 1000], $this->stock($this->m1));
        $this->assertEquals([0, 0], $this->stock($this->fg));
        $this->as('acc')->postJson("/api/production/batches/{$big['id']}/cancel")->assertOk();
        $this->as('acc')->postJson("/api/production/batches/{$big['id']}/cancel")->assertStatus(422);

        // Actual use can differ from the request; selling the output blocks a later reversal.
        $b = $this->request(10)->json();
        $this->as('admin')->postJson("/api/production/batches/{$b['id']}/approve");
        $used = [$b['lines'][0]['id'] => 22, $b['lines'][1]['id'] => 5];
        $this->as('acc')->postJson("/api/production/batches/{$b['id']}/complete", ['date' => '2026-12-03', 'produced_qty' => 10, 'used' => $used])->assertOk()->assertJsonPath('total_cost', 320);
        $cust = $this->as('acc')->postJson('/api/accounting/parties', ['kind' => 'customer', 'name' => 'C'])->json();
        $this->as('acc')->postJson('/api/trade/sales', ['date' => '2026-12-04', 'party_id' => $cust['id'], 'warehouse_id' => $this->wh, 'lines' => [['product_id' => $this->fg, 'qty' => 4, 'rate' => 80]]])->assertCreated();
        $this->as('acc')->postJson("/api/production/batches/{$b['id']}/reverse")->assertStatus(422);
        $this->assertEquals(0, $this->as('acc')->getJson('/api/accounting/reports/balance-sheet?as_on=2026-12-31')->json('difference'));
    }

    public function test_extra_material_needs_reapproval_and_product_order_link(): void
    {
        $b = $this->request(10)->json();
        $this->as('admin')->postJson("/api/production/batches/{$b['id']}/approve")->assertOk();
        $this->as('acc')->postJson("/api/production/batches/{$b['id']}/materials", ['product_id' => $this->m2, 'qty' => 2])->assertOk()->assertJsonPath('status', 'requested');
        $this->as('acc')->postJson("/api/production/batches/{$b['id']}/materials", ['product_id' => $this->fg, 'qty' => 2])->assertStatus(422);

        $cust = $this->as('acc')->postJson('/api/accounting/parties', ['kind' => 'customer', 'name' => 'C'])->json();
        $po = $this->as('acc')->postJson('/api/product-orders', ['party_id' => $cust['id'], 'order_number' => 'PO-9', 'order_date' => '2026-12-01', 'items' => [['sizes' => [['quantity' => 1, 'unit_price' => 1]]]]])->json();
        $body = ['date' => '2026-12-02', 'warehouse_id' => $this->wh, 'product_id' => $this->fg, 'planned_qty' => 5, 'product_order_id' => $po['id']];
        $this->as('acc')->postJson('/api/production/batches', $body)->assertStatus(422); // order still draft
        $this->as('acc')->postJson("/api/product-orders/{$po['id']}/status", ['status' => 'confirmed'])->assertOk();
        $this->as('acc')->postJson('/api/production/batches', $body)->assertCreated();
        $this->assertEquals('in_production', $this->as('acc')->getJson("/api/product-orders/{$po['id']}")->json('status'));
    }

    public function test_recipe_rules_daily_log_and_access(): void
    {
        $this->as('acc')->postJson('/api/production/boms', ['product_id' => $this->fg, 'quantity' => 1, 'lines' => [['product_id' => $this->fg, 'quantity' => 1, 'kind' => 'consume']]])->assertStatus(422);
        $nobom = $this->as('acc')->postJson('/api/trade/products', ['code' => 'X', 'name' => 'X'])->json('id');
        $this->as('acc')->postJson('/api/production/batches', ['date' => '2026-12-02', 'warehouse_id' => $this->wh, 'product_id' => $nobom, 'planned_qty' => 1])->assertStatus(422);

        $d = $this->as('acc')->postJson('/api/production/daily', ['date' => '2026-12-02', 'product_id' => $this->fg, 'quantity' => 12])->assertCreated()->assertJsonPath('production_no', 'DP000001')->json();
        $this->assertEquals([0, 0], $this->stock($this->fg)); // the daily log never touches stock
        $this->as('acc')->deleteJson("/api/production/daily/{$d['id']}")->assertNoContent();
        $this->as('hr')->getJson('/api/production/batches')->assertForbidden();
    }
}
