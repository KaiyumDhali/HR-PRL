<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.seed.demo' => false, 'services.seed.admin_password' => 'secret-pass']);
        $this->seed();
        User::create(['name' => 'Acc', 'email' => 'acc@example.com', 'password' => 'pw-pass-123', 'role' => 'accountant']);
        User::create(['name' => 'Emp', 'email' => 'emp@example.com', 'password' => 'pw-pass-123', 'role' => 'employee']);
    }

    private function as(string $email, string $pw = 'pw-pass-123'): static
    {
        $this->flushHeaders();

        return $this->withToken($this->postJson('/api/login', ['email' => $email, 'password' => $pw])->assertOk()->json('token'));
    }

    private function id(string $name): int
    {
        return Account::where('name', $name)->value('id');
    }

    public function test_roles_are_enforced(): void
    {
        $this->as('emp@example.com')->getJson('/api/accounting/accounts')->assertForbidden();
        $this->as('acc@example.com')->getJson('/api/accounting/accounts')->assertOk();
        $this->as('acc@example.com')->getJson('/api/users')->assertForbidden();
    }

    public function test_unbalanced_or_bad_journal_is_rejected(): void
    {
        $api = $this->as('acc@example.com');
        $base = ['type' => 'JV', 'date' => '2026-12-01'];
        $api->postJson('/api/accounting/vouchers', $base + ['lines' => [
            ['account_id' => $this->id('Cash'), 'debit' => 100], ['account_id' => $this->id('Sales'), 'credit' => 90]]])->assertStatus(422);
        $api->postJson('/api/accounting/vouchers', $base + ['lines' => [
            ['account_id' => $this->id('Cash'), 'debit' => 100], ['account_id' => $this->id('Cash'), 'credit' => 100]]])->assertStatus(422);
        $api->postJson('/api/accounting/vouchers', $base + ['lines' => [
            ['account_id' => $this->id('Cash'), 'debit' => 100, 'credit' => 100], ['account_id' => $this->id('Sales'), 'credit' => 0]]])->assertStatus(422);
        $this->assertDatabaseCount('vouchers', 0);
    }

    public function test_books_stay_balanced_and_void_removes_effect(): void
    {
        $api = $this->as('acc@example.com');
        $cash = $this->id('Cash');
        $api->postJson('/api/accounting/vouchers', ['type' => 'JV', 'date' => '2026-12-01', 'narration' => 'Capital', 'lines' => [
            ['account_id' => $cash, 'debit' => 50000], ['account_id' => $this->id('Owner Capital'), 'credit' => 50000]]])->assertCreated()
            ->assertJsonPath('voucher_no', '01JV000001');
        $cust = $api->postJson('/api/accounting/parties', ['kind' => 'customer', 'name' => 'Rahim Traders', 'mobile' => '017'])->assertCreated()->json();
        $sale = $api->postJson('/api/accounting/vouchers', ['type' => 'JV', 'date' => '2026-12-02', 'lines' => [
            ['account_id' => $cust['account_id'], 'debit' => 12000.50], ['account_id' => $this->id('Sales'), 'credit' => 12000.50]]])->assertCreated()->json();
        $rec = $api->postJson('/api/accounting/vouchers', ['type' => 'CR', 'date' => '2026-12-03', 'cash_account_id' => $cash,
            'lines' => [['account_id' => $cust['account_id'], 'amount' => 5000]]])->assertCreated()->assertJsonPath('voucher_no', '01CR000001')->json();

        $tb = $api->getJson('/api/accounting/reports/trial-balance?as_on=2026-12-31')->assertOk()->json();
        $this->assertEquals($tb['total_debit'], $tb['total_credit']);
        $this->assertEquals(7000.5, $api->getJson('/api/accounting/reports/outstanding/customer?as_on=2026-12-31')->json('total'));
        $bs = $api->getJson('/api/accounting/reports/balance-sheet?as_on=2026-12-31')->json();
        $this->assertEquals(0, $bs['difference']);
        $this->assertEquals(12000.5, $api->getJson('/api/accounting/reports/profit-loss?from=2026-12-01&to=2026-12-31')->json('net_profit'));
        $led = $api->getJson("/api/accounting/reports/ledger?account_id={$cust['account_id']}&from=2026-12-01&to=2026-12-31")->json();
        $this->assertEquals(7000.5, $led['closing']);

        $api->postJson("/api/accounting/vouchers/{$sale['id']}/void")->assertOk()->assertJsonPath('status', 'void');
        $api->postJson("/api/accounting/vouchers/{$sale['id']}/void")->assertStatus(422);
        $bs = $api->getJson('/api/accounting/reports/balance-sheet?as_on=2026-12-31')->json();
        $this->assertEquals(0, $bs['difference']); // customer now has an advance of 5000 => liability
        $this->assertEquals(5000, collect($bs['liabilities'])->firstWhere('group', 'Advance from customers')['total']);

        $api->deleteJson("/api/accounting/parties/{$cust['id']}")->assertStatus(422); // has transactions
        $api->deleteJson('/api/accounting/accounts/'.$cash)->assertStatus(422);
    }

    public function test_party_without_history_can_be_deleted(): void
    {
        $api = $this->as('acc@example.com');
        $s = $api->postJson('/api/accounting/parties', ['kind' => 'supplier', 'name' => 'ABC Supply'])->assertCreated()->json();
        $api->postJson('/api/accounting/parties', ['kind' => 'customer', 'name' => 'ABC Supply'])->assertStatus(422);
        $api->deleteJson("/api/accounting/parties/{$s['id']}")->assertNoContent();
        $this->assertDatabaseMissing('accounts', ['name' => 'ABC Supply']);
    }
}
