<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SystemTest extends TestCase
{
    use RefreshDatabase;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.seed.demo' => false, 'services.seed.admin_password' => 'secret-pass', 'services.seed.admin_email' => 'admin@example.com']);
        $this->seed();
        foreach (['accountant', 'hr', 'employee'] as $role) {
            User::create(['name' => $role, 'email' => "$role@example.com", 'password' => 'pw-pass-123', 'role' => $role]);
        }
        foreach (['admin' => ['admin@example.com', 'secret-pass'], 'accountant' => ['accountant@example.com', 'pw-pass-123'], 'hr' => ['hr@example.com', 'pw-pass-123'], 'employee' => ['employee@example.com', 'pw-pass-123']] as $k => [$e, $p]) {
            $this->flushHeaders();
            $this->tokens[$k] = $this->postJson('/api/login', ['email' => $e, 'password' => $p])->assertOk()->json('token');
        }
    }

    private function as(string $who): static
    {
        $this->flushHeaders();

        return $this->withToken($this->tokens[$who]);
    }

    public function test_notifications_follow_the_role(): void
    {
        $cust = $this->as('accountant')->postJson('/api/accounting/parties', ['kind' => 'customer', 'name' => 'C'])->json();
        $p = $this->as('accountant')->postJson('/api/trade/products', ['code' => 'P', 'name' => 'P', 'reorder_level' => 5])->json('id');
        $this->as('accountant')->postJson('/api/sales-orders', ['party_id' => $cust['id'], 'order_date' => '2026-12-01', 'lines' => [['product_id' => $p, 'qty' => 1, 'rate' => 1]]])->assertCreated();

        $titles = fn (string $who) => collect($this->as($who)->getJson('/api/notifications')->assertOk()->json('items'))->pluck('title')->all();
        $this->assertContains('Sales orders waiting for approval', $titles('admin'));
        $this->assertNotContains('Sales orders waiting for approval', $titles('accountant')); // approval is the admin's job
        $this->assertSame([], $titles('employee'));
        $this->assertEquals(0, $this->as('hr')->getJson('/api/notifications')->json('total'));
    }

    public function test_company_details_and_settings(): void
    {
        $s = $this->as('admin')->getJson('/api/settings')->assertOk()->json();
        $s['company_name'] = 'Acme BD Ltd.';
        $s['vat_reg_no'] = 'BIN-123';
        $s['default_vat_rate'] = 15;
        $this->as('admin')->putJson('/api/settings', $s)->assertOk();
        $this->as('accountant')->getJson('/api/company')->assertOk()->assertJsonPath('vat_reg_no', 'BIN-123')->assertJsonPath('default_vat_rate', 15)->assertJsonMissingPath('tax_slabs');
        $this->as('accountant')->getJson('/api/settings')->assertForbidden();
        $this->as('employee')->getJson('/api/company')->assertForbidden();
        $s['default_vat_rate'] = 150;
        $this->as('admin')->putJson('/api/settings', $s)->assertStatus(422);
    }

    public function test_backup_is_admin_only_and_names_are_checked(): void
    {
        $this->as('accountant')->postJson('/api/backups')->assertForbidden();
        $this->as('hr')->getJson('/api/backups')->assertForbidden();
        $this->as('admin')->postJson('/api/backups')->assertStatus(422); // in-memory test database is not a file
        foreach (['x.sql', '..%2F..%2F.env', 'db_backup_2026_01_01_000000.sql'] as $bad) {
            $this->as('admin')->getJson("/api/backups/$bad")->assertNotFound();
            $this->as('admin')->deleteJson("/api/backups/$bad")->assertNotFound();
        }
    }

    public function test_backup_service_writes_a_consistent_copy_and_prunes(): void
    {
        Storage::fake('local');
        $file = tempnam(sys_get_temp_dir(), 'bk').'.sqlite';
        touch($file);
        config(['database.connections.bk' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge('bk');
        DB::connection('bk')->statement('create table t (id integer primary key, v text)');
        DB::connection('bk')->table('t')->insert(['v' => 'hello']);

        $svc = app(BackupService::class);
        $name = $svc->create('bk');
        $this->assertMatchesRegularExpression('/^db_backup_\d{4}_\d{2}_\d{2}_\d{6}\.sqlite$/', $name);
        $copy = Storage::disk('local')->path($svc->path($name));
        $pdo = new \PDO("sqlite:$copy");
        $this->assertEquals('hello', $pdo->query('select v from t')->fetchColumn());
        $this->assertCount(1, $svc->list());

        Storage::disk('local')->put('backups/db_backup_2020_01_01_000000.sqlite', 'old');
        $this->assertEquals(1, $svc->prune(1));
        $this->assertCount(1, $svc->list());
        @unlink($file);
    }
}
