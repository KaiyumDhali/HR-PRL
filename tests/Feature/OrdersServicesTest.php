<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrdersServicesTest extends TestCase
{
    use RefreshDatabase;

    private $api;
    private int $wh;
    private int $pid;
    private array $cust;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.seed.demo' => false, 'services.seed.admin_password' => 'secret-pass']);
        $this->seed();
        User::create(['name' => 'Acc', 'email' => 'acc@example.com', 'password' => 'pw-pass-123', 'role' => 'accountant']);
        $this->api = $this->withToken($this->postJson('/api/login', ['email' => 'acc@example.com', 'password' => 'pw-pass-123'])->json('token'));
        $this->wh = $this->api->postJson('/api/warehouses', ['name' => 'Main'])->json('id');
        $this->cust = $this->api->postJson('/api/accounting/parties', ['kind' => 'customer', 'name' => 'Buyer'])->json();
        $sup = $this->api->postJson('/api/accounting/parties', ['kind' => 'supplier', 'name' => 'Seller'])->json();
        $this->pid = $this->api->postJson('/api/trade/products', ['code' => 'AC1', 'name' => 'AC Unit'])->json('id');
        $this->api->postJson('/api/trade/purchases', ['date' => '2026-12-01', 'party_id' => $sup['id'], 'warehouse_id' => $this->wh, 'lines' => [['product_id' => $this->pid, 'qty' => 10, 'rate' => 100]]])->assertCreated();
    }

    private function order(array $over = [])
    {
        return $this->api->postJson('/api/sales-orders', $over + ['party_id' => $this->cust['id'], 'order_date' => '2026-12-03', 'lines' => [['product_id' => $this->pid, 'qty' => 4, 'rate' => 150, 'discount' => 60]]]);
    }

    public function test_sales_order_flow_to_invoice_once(): void
    {
        $o = $this->order()->assertCreated()->assertJsonPath('order_no', 'ORD000001')->json();
        $this->api->postJson("/api/sales-orders/{$o['id']}/invoice", ['date' => '2026-12-04', 'warehouse_id' => $this->wh])->assertStatus(422); // not approved
        $this->api->postJson("/api/sales-orders/{$o['id']}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->api->putJson("/api/sales-orders/{$o['id']}", ['party_id' => $this->cust['id'], 'order_date' => '2026-12-03', 'lines' => [['product_id' => $this->pid, 'qty' => 1, 'rate' => 1]]])->assertStatus(422); // locked

        $sum = $this->api->getJson('/api/sales-orders/summary')->json('rows.0');
        $this->assertEquals(4, $sum['ordered']);
        $this->assertEquals(0, $sum['short']);

        $inv = $this->api->postJson("/api/sales-orders/{$o['id']}/invoice", ['date' => '2026-12-04', 'warehouse_id' => $this->wh])->assertCreated()->json();
        $this->assertEquals(540, $inv['lines'][0]['net']);
        $this->assertEquals(6, Product::find($this->pid)->stock_qty);
        $this->api->postJson("/api/sales-orders/{$o['id']}/invoice", ['date' => '2026-12-04', 'warehouse_id' => $this->wh])->assertStatus(422); // only once
        $this->api->postJson("/api/sales-orders/{$o['id']}/cancel")->assertStatus(422);
        $this->assertEquals(0, $this->api->getJson('/api/accounting/reports/balance-sheet?as_on=2026-12-31')->json('difference'));
    }

    public function test_order_validation(): void
    {
        $sup = $this->api->postJson('/api/accounting/parties', ['kind' => 'supplier', 'name' => 'S2'])->json();
        $this->order(['party_id' => $sup['id']])->assertStatus(422);
        $this->order(['lines' => [['product_id' => $this->pid, 'qty' => 1, 'rate' => 10, 'discount' => 50]]])->assertStatus(422);
        $this->order(['lines' => [['product_id' => $this->pid, 'qty' => 1, 'rate' => 10], ['product_id' => $this->pid, 'qty' => 1, 'rate' => 10]]])->assertStatus(422);
        $o = $this->order()->json();
        $this->api->postJson("/api/sales-orders/{$o['id']}/cancel")->assertOk();
        $this->api->postJson("/api/sales-orders/{$o['id']}/approve")->assertStatus(422);
    }

    public function test_service_contract_visits_and_billing(): void
    {
        $c = $this->api->postJson('/api/services/contracts', ['party_id' => $this->cust['id'], 'product_id' => $this->pid, 'service_type' => 'free', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'quantity' => 2, 'visits' => 3])
            ->assertCreated()->json();
        $this->assertCount(3, $c['visits']);
        $this->api->postJson('/api/services/contracts', ['party_id' => $this->cust['id'], 'product_id' => $this->pid, 'service_type' => 'free', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'quantity' => 1, 'visit_dates' => ['2027-01-05']])->assertStatus(422);

        $v = $c['visits'][0]['id'];
        $this->api->postJson("/api/services/visits/$v/complete", ['actual_date' => '2026-12-05'])->assertStatus(422); // technician required
        $this->api->postJson("/api/services/visits/$v/complete", ['actual_date' => '2026-12-05', 'technician' => 'Sajon', 'invoice' => [
            'warehouse_id' => $this->wh, 'lines' => [['product_id' => $this->pid, 'qty' => 1, 'rate' => 300]]]])->assertOk()->assertJsonPath('status', 'done');
        $this->assertEquals(9, Product::find($this->pid)->stock_qty);
        $this->api->postJson("/api/services/visits/$v/complete", ['actual_date' => '2026-12-05', 'technician' => 'X'])->assertStatus(422);
        $this->api->postJson("/api/services/visits/$v/reopen")->assertStatus(422); // billed
        $this->assertCount(2, $this->api->getJson('/api/services/visits?status=pending')->json('data'));
        $this->api->deleteJson("/api/services/contracts/{$c['id']}")->assertStatus(422);
    }

    public function test_product_order_totals_status_and_image(): void
    {
        Storage::fake('local');
        $size = ProductAttribute::create(['kind' => 'size', 'name' => '42'])->id;
        $body = ['party_id' => $this->cust['id'], 'order_number' => 'PO-1', 'order_date' => '2026-12-03', 'items' => [
            ['colors' => ['Black', 'Brown'], 'sizes' => [['size_id' => $size, 'quantity' => 10, 'unit_price' => 25.5], ['quantity' => 5, 'unit_price' => 30]]]]];
        $o = $this->api->postJson('/api/product-orders', $body)->assertCreated()->json();
        $this->assertEquals(15, $o['total_qty']);
        $this->assertEquals(405, $o['total_amount']);
        $this->api->postJson('/api/product-orders', $body)->assertStatus(422); // duplicate number

        $itemId = $o['items'][0]['id'];
        $this->api->post("/api/product-orders/items/$itemId/image", ['image' => UploadedFile::fake()->image('a.png')])->assertOk();
        $this->api->getJson("/api/product-orders/items/$itemId/image")->assertOk();
        $this->api->postJson("/api/product-orders/{$o['id']}/status", ['status' => 'completed'])->assertStatus(422); // skip
        $this->api->postJson("/api/product-orders/{$o['id']}/status", ['status' => 'confirmed'])->assertOk();
        $this->api->putJson("/api/product-orders/{$o['id']}", $body)->assertStatus(422); // not draft
        $this->api->deleteJson("/api/product-orders/{$o['id']}")->assertStatus(422);
    }

    public function test_hr_cannot_use_them(): void
    {
        User::create(['name' => 'H', 'email' => 'h@example.com', 'password' => 'pw-pass-123', 'role' => 'hr']);
        $this->flushHeaders();
        $t = $this->postJson('/api/login', ['email' => 'h@example.com', 'password' => 'pw-pass-123'])->json('token');
        foreach (['sales-orders', 'services/visits', 'product-orders'] as $p) {
            $this->withToken($t)->getJson("/api/$p")->assertForbidden();
        }
    }
}
