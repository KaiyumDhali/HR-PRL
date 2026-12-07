<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\AccountGroup;
use Illuminate\Database\Seeder;

/** Standard chart of accounts. Idempotent. System groups are found by system_key, never by id. */
class ChartOfAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $g = fn (string $code, string $name, string $nature, ?AccountGroup $parent = null, ?string $key = null) => AccountGroup::firstOrCreate(
            ['code' => $code], ['name' => $name, 'nature' => $nature, 'parent_id' => $parent?->id, 'system_key' => $key]);

        $assets = $g('1', 'Assets', 'asset');
        $liab = $g('2', 'Liabilities', 'liability');
        $equity = $g('3', 'Equity', 'equity');
        $income = $g('4', 'Income', 'income');
        $expense = $g('5', 'Expenses', 'expense');

        $cash = $g('1-01', 'Cash in Hand', 'asset', $assets, 'cash');
        $bank = $g('1-02', 'Cash at Bank', 'asset', $assets, 'bank');
        $g('1-03', 'Accounts Receivable', 'asset', $assets, 'receivable');
        $g('2-01', 'Accounts Payable', 'liability', $liab, 'payable');
        $g('2-02', 'Other Liabilities', 'liability', $liab);
        $capital = $g('3-01', 'Capital', 'equity', $equity);
        $sales = $g('4-01', 'Sales Revenue', 'income', $income);
        $g('4-02', 'Other Income', 'income', $income);
        $salary = $g('5-01', 'Salary & Wages', 'expense', $expense);
        $g('5-02', 'Purchases', 'expense', $expense);
        $g('5-03', 'Operating Expenses', 'expense', $expense);

        foreach ([[$cash, 'Cash'], [$bank, 'Bank'], [$capital, 'Owner Capital'], [$sales, 'Sales'], [$salary, 'Salary Expense']] as [$group, $name]) {
            Account::firstOrCreate(['name' => $name], ['group_id' => $group->id]);
        }
    }
}
