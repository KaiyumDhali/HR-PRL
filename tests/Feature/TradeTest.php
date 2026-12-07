<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TradeTest extends TestCase
{
    use RefreshDatabase;

    private $api;
    private int $wh;
    private int $cash;
    private array $cust;
    private array $sup;
    private int $pid;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.seed.demo' => false, 'services.seed.admin_password' => 'secret-pass']);
        $this->seed();
        User::create(['name' => 'Acc', 'email' => 'acc@example.com', 'password' => 'pw-pass-123', 'role' => 'accountant']);
        $this->api = $this->withToken($this->postJson('/api/login', ['email' => 'acc@example.com', 'password' => 'pw-pass-123'])->json('token'));
        $this->wh = $this->api->postJson('/api/warehouses', ['name' => 'Main'])->assertCreated()->json('id');
        $this->cash = Account::where('name', 'Cash')->value('id');
        $this->cust = $this->api->postJson('/api/accounting/parties', ['kind' => 'customer', 'name' => 'Buyer'])->json();
        $this->sup = $this->api->postJson('/api/accounting/parties', ['kind' => 'supplier', 'name' => 'Seller'])->json();
        $this->pid = $this->api->postJson('/api/trade/products', ['code' => 'P1', 'name' => 'Soap', 'sale_price' => 150])->assertCreated()->json('id');
    }

    private function buy(float $qty, float $rate, array $extra = [])
    {
        return $this->api->postJson('/api/trade/purchases', $extra + ['date' => '2026-12-01', 'party_id' => $this->sup['id'], 'warehouse_id' => $this->wh, 'lines' => [['product_id' => $this->pid, 'qty' => $qty, 'rate' => $rate]]]);
    }

    private function sell(float $qty, float $rate, array $extra = [])
    {
        return $this->api->postJson('/api/trade/sales', $extra + ['date' => '2026-12-02', 'party_id' => $this->cust['id'], 'warehouse_id' => $this->wh, 'lines' => [['product_id' => $this->pid, 'qty' => $qty, 'rate' => $rate]]]);
    }

    private function bs(): array
    {
        return $this->api->getJson('/api/accounting/reports/balance-sheet?as_on=2026-12-31')->json();
    }

    public function test_full_cycle_keeps_stock_and_books_consistent(): void
    {
        $this->buy(10, 100)->assertCreated()->assertJsonPath('invoice_no', 'PI000001');
        $this->buy(10, 120, ['paid' => 500, 'cash_account_id' => $this->cash])->assertCreated(); // avg cost 110
        $this->assertEquals(20, Product::find($this->pid)->stock_qty);
        $this->assertEquals(2200, Product::find($this->pid)->stock_value);

        $sale = $this->sell(4, 150, ['discount' => 60, 'vat_rate' => 10, 'paid' => 100, 'cash_account_id' => $this->cash])->assertCreated()->json();
        $this->assertEquals(540, $sale['lines'][0]['net']);
        $this->assertEquals(594, $sale['total']); // 600 - 60 + 10% vat
        $this->assertEquals(16, Product::find($this->pid)->stock_qty);
        $this->assertEquals(1760, Product::find($this->pid)->stock_value); // 4 x 110 left the stock

        $this->assertEquals(0, $this->bs()['difference']);
        $this->assertEquals(494, $this->api->getJson('/api/accounting/reports/outstanding/customer?as_on=2026-12-31')->json('total'));
        $this->assertEquals(1700, $this->api->getJson('/api/accounting/reports/outstanding/supplier?as_on=2026-12-31')->json('total'));
        $this->assertEquals(100, $this->api->getJson('/api/accounting/reports/profit-loss?from=2026-12-01&to=2026-12-31')->json('net_profit')); // 540 - 440
        $this->assertEquals(1760, $this->api->getJson('/api/trade/reports/stock')->json('total_value'));

        // Return 1 unit, then 3 (the rest); a further return must fail.
        $line = $sale['lines'][0]['id'];
        $this->api->postJson("/api/trade/invoice/{$sale['id']}/return", ['date' => '2026-12-03', 'items' => [['line_id' => $line, 'qty' => 1]]])->assertCreated()->assertJsonPath('total', 148.5);
        $this->api->postJson("/api/trade/invoice/{$sale['id']}/return", ['date' => '2026-12-03', 'items' => [['line_id' => $line, 'qty' => 4]]])->assertStatus(422);
        $this->api->postJson("/api/trade/invoice/{$sale['id']}/return", ['date' => '2026-12-03', 'refund' => 445.5, 'cash_account_id' => $this->cash, 'items' => [['line_id' => $line, 'qty' => 3]]])->assertCreated()->assertJsonPath('total', 445.5);
        $this->assertEquals(20, Product::find($this->pid)->stock_qty);
        $this->assertEquals(2200, Product::find($this->pid)->stock_value);
        $this->assertEquals(0, $this->bs()['difference']);
        $this->assertEquals(0, $this->api->getJson('/api/accounting/reports/profit-loss?from=2026-12-01&to=2026-12-31')->json('net_profit'));

        // The original sale cannot be voided while returns exist.
        $this->api->postJson("/api/trade/invoice/{$sale['id']}/void")->assertStatus(422);
    }

    public function test_stock_cannot_go_negative_and_bad_input_is_rejected(): void
    {
        $this->buy(5, 100)->assertCreated();
        $this->sell(6, 150)->assertStatus(422)->assertJsonFragment(['message' => 'Not enough stock of Soap in Main.']);
        $this->sell(1, 150, ['discount' => 999])->assertStatus(422);
        $this->sell(1, 150, ['paid' => 500, 'cash_account_id' => $this->cash])->assertStatus(422);
        $this->sell(1, 150, ['paid' => 50])->assertStatus(422); // no cash account
        $this->api->postJson('/api/trade/sales', ['date' => '2026-12-02', 'party_id' => $this->sup['id'], 'warehouse_id' => $this->wh, 'lines' => [['product_id' => $this->pid, 'qty' => 1, 'rate' => 5]]])->assertStatus(422);
        $this->assertEquals(5, Product::find($this->pid)->stock_qty);
        $this->assertDatabaseCount('invoices', 1); // failed sales left nothing behind
        $this->assertEquals(0, $this->bs()['difference']);
    }

    public function test_void_restores_stock_and_books(): void
    {
        $this->buy(10, 100)->assertCreated();
        $sale = $this->sell(3, 200, ['paid' => 200, 'cash_account_id' => $this->cash])->assertCreated()->json();
        $this->api->postJson("/api/trade/invoice/{$sale['id']}/void")->assertOk()->assertJsonPath('status', 'void');
        $this->assertEquals(10, Product::find($this->pid)->stock_qty);
        $this->assertEquals(1000, Product::find($this->pid)->stock_value);
        $this->assertEquals(0, $this->api->getJson('/api/accounting/reports/outstanding/customer')->json('total'));
        $this->assertEquals(0, $this->api->getJson('/api/accounting/reports/profit-loss?from=2026-12-01&to=2026-12-31')->json('net_profit'));
        $this->api->postJson("/api/trade/invoice/{$sale['id']}/void")->assertStatus(422);
    }

    public function test_credit_limit_transfer_damage_and_purchase_return(): void
    {
        $this->api->putJson("/api/accounting/parties/{$this->cust['id']}", ['name' => 'Buyer', 'credit_limit' => 300])->assertOk();
        $p = $this->buy(10, 100)->assertCreated()->json();
        $this->sell(3, 150)->assertStatus(422); // 450 > 300
        $this->sell(2, 150)->assertCreated();

        $wh2 = $this->api->postJson('/api/warehouses', ['name' => 'Branch'])->json('id');
        $this->api->postJson('/api/trade/stock-docs', ['type' => 'transfer', 'date' => '2026-12-03', 'from_warehouse_id' => $this->wh, 'to_warehouse_id' => $wh2, 'lines' => [['product_id' => $this->pid, 'qty' => 9]]])->assertStatus(422); // only 8 here
        $this->api->postJson('/api/trade/stock-docs', ['type' => 'transfer', 'date' => '2026-12-03', 'from_warehouse_id' => $this->wh, 'to_warehouse_id' => $wh2, 'lines' => [['product_id' => $this->pid, 'qty' => 5]]])->assertCreated()->assertJsonPath('doc_no', 'TR000001');
        $this->api->postJson('/api/trade/stock-docs', ['type' => 'damage', 'date' => '2026-12-03', 'from_warehouse_id' => $wh2, 'lines' => [['product_id' => $this->pid, 'qty' => 1]]])->assertCreated();
        $this->assertEquals(7, Product::find($this->pid)->stock_qty);
        $this->assertEquals(0, $this->bs()['difference']);

        // Purchase return of 2 units: stock in Main is 3, so it works; 4 would fail.
        $line = $p['lines'][0]['id'];
        $this->api->postJson("/api/trade/invoice/{$p['id']}/return", ['date' => '2026-12-04', 'items' => [['line_id' => $line, 'qty' => 4]]])->assertStatus(422);
        $this->api->postJson("/api/trade/invoice/{$p['id']}/return", ['date' => '2026-12-04', 'items' => [['line_id' => $line, 'qty' => 2]]])->assertCreated()->assertJsonPath('total', 200);
        $this->assertEquals(5, Product::find($this->pid)->stock_qty);
        $this->assertEquals(0, $this->bs()['difference']);
    }

    public function test_employee_and_hr_cannot_use_trade(): void
    {
        User::create(['name' => 'E', 'email' => 'e@example.com', 'password' => 'pw-pass-123', 'role' => 'employee']);
        $this->flushHeaders();
        $t = $this->postJson('/api/login', ['email' => 'e@example.com', 'password' => 'pw-pass-123'])->json('token');
        $this->withToken($t)->getJson('/api/trade/products')->assertForbidden();
        $this->withToken($t)->getJson('/api/warehouses')->assertForbidden();
    }
}
