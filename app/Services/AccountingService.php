<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Voucher;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/** Double-entry bookkeeping: every voucher has lines whose debits equal its credits. */
class AccountingService
{
    private const PREFIX = ['CR' => '01CR', 'CP' => '01CP', 'JV' => '01JV'];

    /** Next number of a named sequence; the row is locked so two requests never get the same one. */
    public function next(string $name): int
    {
        return DB::transaction(function () use ($name) {
            DB::table('sequences')->insertOrIgnore(['name' => $name, 'value' => 0]);
            $value = DB::table('sequences')->where('name', $name)->lockForUpdate()->value('value') + 1;
            DB::table('sequences')->where('name', $name)->update(['value' => $value]);

            return $value;
        });
    }

    /** @param array<int,array{account_id:int,debit?:float,credit?:float,memo?:?string}> $lines */
    public function post(string $type, string $date, array $lines, ?string $narration, ?string $reference, ?int $userId): Voucher
    {
        return DB::transaction(function () use ($type, $date, $lines, $narration, $reference, $userId) {
            $clean = [];
            $debit = $credit = 0;
            foreach ($lines as $l) {
                $d = round((float) ($l['debit'] ?? 0), 2);
                $c = round((float) ($l['credit'] ?? 0), 2);
                abort_if($d < 0 || $c < 0 || ($d > 0) === ($c > 0), 422, 'Each line needs either a debit or a credit amount, not both and not zero.');
                $clean[] = ['account_id' => (int) $l['account_id'], 'debit' => $d, 'credit' => $c, 'memo' => $l['memo'] ?? null];
                $debit += round($d * 100);
                $credit += round($c * 100);
            }
            abort_if(count($clean) < 2, 422, 'A voucher needs at least two lines.');
            abort_unless($debit === $credit, 422, 'Total debit must equal total credit.');

            $ids = array_unique(array_column($clean, 'account_id'));
            abort_unless(count($ids) >= 2, 422, 'The voucher must involve at least two different accounts.');
            abort_unless(Account::whereIn('id', $ids)->where('is_active', true)->count() === count($ids), 422, 'Every account must exist and be active.');

            $no = self::PREFIX[$type].str_pad((string) $this->next("voucher_$type"), 6, '0', STR_PAD_LEFT);
            $voucher = Voucher::create(['voucher_no' => $no, 'type' => $type, 'date' => $date, 'narration' => $narration, 'reference' => $reference, 'created_by' => $userId]);
            $voucher->lines()->createMany($clean);
            Audit::log("voucher.$type", $no);

            return $voucher->load('lines.account:id,name');
        });
    }

    public function void(Voucher $voucher, int $userId): Voucher
    {
        abort_unless($voucher->status === 'posted', 422, 'This voucher is already void.');
        $voucher->update(['status' => 'void', 'voided_by' => $userId]);
        Audit::log('voucher.void', $voucher->voucher_no);

        return $voucher;
    }

    private function lines()
    {
        return DB::table('voucher_lines as l')->join('vouchers as v', 'v.id', '=', 'l.voucher_id')->where('v.status', 'posted');
    }

    /** Opening balance, running rows and closing balance (debit minus credit) of one account. */
    public function ledger(int $accountId, string $from, string $to): array
    {
        $opening = (float) $this->lines()->where('l.account_id', $accountId)->where('v.date', '<', $from)->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as b')->value('b');
        $rows = $this->lines()->where('l.account_id', $accountId)->whereBetween('v.date', [$from, $to])
            ->orderBy('v.date')->orderBy('v.id')->orderBy('l.id')
            ->get(['v.id as voucher_id', 'v.voucher_no', 'v.type', 'v.date', 'v.narration', 'l.debit', 'l.credit', 'l.memo']);
        $balance = round($opening, 2);
        $out = [];
        foreach ($rows as $r) {
            $balance = round($balance + $r->debit - $r->credit, 2);
            $out[] = ['voucher_id' => $r->voucher_id, 'voucher_no' => $r->voucher_no, 'type' => $r->type, 'date' => $r->date, 'narration' => $r->narration ?: $r->memo,
                'debit' => (float) $r->debit, 'credit' => (float) $r->credit, 'balance' => $balance];
        }

        return ['opening' => round($opening, 2), 'rows' => $out, 'closing' => $balance,
            'total_debit' => round(collect($out)->sum('debit'), 2), 'total_credit' => round(collect($out)->sum('credit'), 2)];
    }

    /** Debit minus credit for every account up to a date. */
    public function balances(string $asOn, ?string $from = null): \Illuminate\Support\Collection
    {
        $q = $this->lines()->where('v.date', '<=', $asOn)->when($from, fn ($q) => $q->where('v.date', '>=', $from))
            ->groupBy('l.account_id')->selectRaw('l.account_id, SUM(l.debit) as debit, SUM(l.credit) as credit')->get()->keyBy('account_id');

        return Account::with('group.parent')->orderBy('name')->get()->map(function ($a) use ($q) {
            $row = $q->get($a->id);

            return ['account' => $a, 'debit' => round((float) ($row->debit ?? 0), 2), 'credit' => round((float) ($row->credit ?? 0), 2)];
        });
    }

    public function trialBalance(string $asOn): array
    {
        $rows = $this->balances($asOn)->filter(fn ($r) => $r['debit'] || $r['credit'])->map(function ($r) {
            $net = round($r['debit'] - $r['credit'], 2);

            return ['account_id' => $r['account']->id, 'name' => $r['account']->name, 'group' => $r['account']->group->name,
                'debit' => $net > 0 ? $net : 0, 'credit' => $net < 0 ? -$net : 0];
        })->values();

        return ['rows' => $rows->all(), 'total_debit' => round($rows->sum('debit'), 2), 'total_credit' => round($rows->sum('credit'), 2)];
    }

    public function profitLoss(string $from, string $to): array
    {
        $income = $expense = [];
        foreach ($this->balances($to, $from) as $r) {
            $nature = $r['account']->group->nature;
            if ($nature === 'income' && ($amount = round($r['credit'] - $r['debit'], 2)) != 0) {
                $income[] = ['name' => $r['account']->name, 'amount' => $amount];
            } elseif ($nature === 'expense' && ($amount = round($r['debit'] - $r['credit'], 2)) != 0) {
                $expense[] = ['name' => $r['account']->name, 'amount' => $amount];
            }
        }
        $ti = round(collect($income)->sum('amount'), 2);
        $te = round(collect($expense)->sum('amount'), 2);

        return ['income' => $income, 'expense' => $expense, 'total_income' => $ti, 'total_expense' => $te, 'net_profit' => round($ti - $te, 2)];
    }

    /**
     * Balance sheet as on a date. Customer credit balances count as liabilities and supplier debit
     * balances as assets. Profit to date is added to equity.
     */
    public function balanceSheet(string $asOn): array
    {
        $sections = ['asset' => [], 'liability' => [], 'equity' => []];
        $income = $expense = 0.0;

        foreach ($this->balances($asOn) as $r) {
            $g = $r['account']->group;
            $net = round($r['debit'] - $r['credit'], 2);
            if ($g->nature === 'income') {
                $income += -$net;

                continue;
            }
            if ($g->nature === 'expense') {
                $expense += $net;

                continue;
            }
            if (abs($net) < 0.005) {
                continue;
            }
            $nature = $g->nature;
            $amount = $nature === 'asset' ? $net : -$net;
            // An account on the "wrong" side moves to the opposite section.
            if ($amount < 0 && in_array($g->system_key, ['receivable', 'payable'], true)) {
                $nature = $nature === 'asset' ? 'liability' : 'asset';
                $amount = -$amount;
                $heading = $g->system_key === 'receivable' ? 'Advance from customers' : 'Advance to suppliers';
            } else {
                $heading = ($g->parent?->name ?? $g->name);
            }
            $sections[$nature][$heading]['items'][] = ['name' => $r['account']->name, 'amount' => $amount];
            $sections[$nature][$heading]['total'] = round(($sections[$nature][$heading]['total'] ?? 0) + $amount, 2);
        }
        $profit = round($income - $expense, 2);
        $totals = [];
        $shaped = [];
        foreach ($sections as $nature => $groups) {
            $totals[$nature] = round(collect($groups)->sum('total'), 2);
            $shaped[$nature] = collect($groups)->map(fn ($g, $name) => ['group' => $name] + $g)->values()->all();
        }
        $totals['equity'] = round($totals['equity'] + $profit, 2);

        return ['as_on' => $asOn, 'assets' => $shaped['asset'], 'liabilities' => $shaped['liability'], 'equity' => $shaped['equity'], 'net_profit' => $profit,
            'total_assets' => $totals['asset'], 'total_liabilities' => $totals['liability'], 'total_equity' => $totals['equity'],
            'difference' => round($totals['asset'] - $totals['liability'] - $totals['equity'], 2)];
    }

    /** Accounts of a system group with their balance. Receivables: debit balances. Payables: credit balances. */
    public function partyBalances(string $systemKey, string $asOn): array
    {
        $group = AccountGroup::where('system_key', $systemKey)->firstOrFail();
        $sign = $systemKey === 'receivable' ? 1 : -1;
        $rows = $this->balances($asOn)->filter(fn ($r) => $r['account']->group_id === $group->id)
            ->map(fn ($r) => ['account_id' => $r['account']->id, 'name' => $r['account']->name, 'mobile' => $r['account']->mobile, 'balance' => round(($r['debit'] - $r['credit']) * $sign, 2)])
            ->filter(fn ($r) => $r['balance'] > 0)->values();

        return ['rows' => $rows->all(), 'total' => round($rows->sum('balance'), 2)];
    }
}
