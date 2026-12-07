<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Product;
use App\Models\StockDoc;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Sales, purchases, returns, transfers and damage. Every document posts balanced accounting entries
 * and stock moves in one transaction. Amounts are computed here, never taken from the client.
 */
class TradeService
{
    private const PREFIX = ['sale' => 'SI', 'purchase' => 'PI', 'sale_return' => 'SR', 'purchase_return' => 'PR'];

    public function __construct(private AccountingService $acc, private StockService $stock) {}

    private static function cents(float $v): int
    {
        return (int) round($v * 100);
    }

    private static function money(int $c): float
    {
        return $c / 100;
    }

    /** Split $total cents across weights; the last weight absorbs the rounding remainder. */
    private static function split(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $out = [];
        $left = $total;
        $last = array_key_last($weights);
        foreach ($weights as $k => $w) {
            $part = $k === $last ? $left : ($sum > 0 ? (int) round($total * $w / $sum) : 0);
            $out[$k] = $part;
            $left -= $part;
        }

        return $out;
    }

    private function acct(string $key): int
    {
        $group = AccountGroup::where('system_key', $key)->firstOrFail();

        return Account::where('group_id', $group->id)->where('is_active', true)->orderBy('id')->firstOrFail()->id;
    }

    private function cashAccount(int $id): int
    {
        abort_unless(Account::where('id', $id)->whereHas('group', fn ($g) => $g->whereIn('system_key', ['cash', 'bank']))->exists(), 422, 'Choose a cash or bank account.');

        return $id;
    }

    private function party(int $id, string $kind): Party
    {
        $p = Party::findOrFail($id);
        abort_unless($p->kind === $kind && $p->is_active, 422, "Choose an active $kind.");

        return $p;
    }

    private function balance(int $accountId): float
    {
        return (float) DB::table('voucher_lines as l')->join('vouchers as v', 'v.id', '=', 'l.voucher_id')->where('v.status', 'posted')->where('l.account_id', $accountId)->sum(DB::raw('l.debit - l.credit'));
    }

    private function number(string $type): string
    {
        return self::PREFIX[$type].str_pad((string) $this->acc->next("inv_$type"), 6, '0', STR_PAD_LEFT);
    }

    /** Settlement voucher at the time of the document. Returns voucher id or null. */
    private function settle(string $voucherType, int $partyAccount, ?int $cashAccount, float $amount, string $date, string $ref, ?int $userId): ?int
    {
        if ($amount <= 0) {
            return null;
        }
        abort_unless($cashAccount, 422, 'A cash or bank account is required for the payment.');
        $cash = $this->cashAccount($cashAccount);
        $lines = $voucherType === 'CR'
            ? [['account_id' => $cash, 'debit' => $amount], ['account_id' => $partyAccount, 'credit' => $amount]]
            : [['account_id' => $partyAccount, 'debit' => $amount], ['account_id' => $cash, 'credit' => $amount]];

        return $this->acc->post($voucherType, $date, $lines, "Settlement of $ref", $ref, $userId)->id;
    }

    /** @return array<int,array{product_id:int,qty:float,rate:float}> */
    private function cleanLines(array $lines): array
    {
        $seen = [];
        foreach ($lines as $l) {
            abort_if(isset($seen[$l['product_id']]), 422, 'A product can appear only once per invoice.');
            $seen[$l['product_id']] = true;
        }

        return array_map(fn ($l) => ['product_id' => (int) $l['product_id'], 'qty' => (float) $l['qty'], 'rate' => (float) ($l['rate'] ?? 0)], array_values($lines));
    }

    // ------------------------------------------------------------------ sale
    public function sale(array $d, ?int $userId): Invoice
    {
        return DB::transaction(function () use ($d, $userId) {
            $party = $this->party($d['party_id'], 'customer');
            $lines = $this->cleanLines($d['lines']);
            $products = $this->stock->lock(array_column($lines, 'product_id'));

            $gross = array_map(fn ($l) => self::cents(round($l['qty'] * $l['rate'], 2)), $lines);
            $subtotal = array_sum($gross);
            $discount = self::cents($d['discount'] ?? 0);
            abort_if($discount > $subtotal, 422, 'Discount cannot exceed the subtotal.');
            $nets = array_map(fn ($g, $x) => $g - $x, $gross, self::split($discount, $gross));
            $netTotal = array_sum($nets);
            $vatRate = (float) ($d['vat_rate'] ?? 0);
            $vatTotal = (int) round($netTotal * $vatRate / 100);
            $vats = self::split($vatTotal, $nets);
            $total = $netTotal + $vatTotal;
            abort_unless($total > 0, 422, 'The invoice total must be above zero.');
            $paid = self::cents($d['paid'] ?? 0);
            abort_if($paid > $total, 422, 'Paid amount cannot exceed the invoice total.');
            if ($party->credit_limit > 0) {
                $after = $this->balance($party->account_id) + self::money($total - $paid);
                abort_if($after > $party->credit_limit + 0.005, 422, 'This sale exceeds the customer credit limit.');
            }

            $no = $this->number('sale');
            $costs = [];
            foreach ($lines as $i => $l) {
                $p = $products[$l['product_id']];
                abort_unless($p->is_active, 422, "{$p->name} is inactive.");
                $costs[$i] = $this->stock->issueCost($p, $l['qty']);
                $this->stock->move($p, $d['warehouse_id'], -$l['qty'], -$costs[$i], 'sale', $d['date'], $no);
                $this->stock->adjust($p, -$l['qty'], -$costs[$i]);
            }
            $costCents = array_sum(array_map(fn ($c) => self::cents($c), $costs));

            $journal = [['account_id' => $party->account_id, 'debit' => self::money($total)], ['account_id' => $this->acct('sales'), 'credit' => self::money($netTotal)]];
            if ($vatTotal > 0) {
                $journal[] = ['account_id' => $this->acct('vat'), 'credit' => self::money($vatTotal)];
            }
            if ($costCents > 0) {
                $journal[] = ['account_id' => $this->acct('cogs'), 'debit' => self::money($costCents)];
                $journal[] = ['account_id' => $this->acct('inventory'), 'credit' => self::money($costCents)];
            }
            $voucher = $this->acc->post('JV', $d['date'], $journal, "Sale $no", $no, $userId);
            $pay = $this->settle('CR', $party->account_id, $d['cash_account_id'] ?? null, self::money($paid), $d['date'], $no, $userId);

            $inv = Invoice::create(['invoice_no' => $no, 'type' => 'sale', 'date' => $d['date'], 'party_id' => $party->id, 'warehouse_id' => $d['warehouse_id'],
                'subtotal' => self::money($subtotal), 'discount' => self::money($discount), 'vat_rate' => $vatRate, 'vat' => self::money($vatTotal), 'total' => self::money($total),
                'paid' => self::money($paid), 'narration' => $d['narration'] ?? null, 'voucher_id' => $voucher->id, 'payment_voucher_id' => $pay, 'created_by' => $userId]);
            foreach ($lines as $i => $l) {
                $inv->lines()->create(['product_id' => $l['product_id'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'gross' => self::money($gross[$i]), 'net' => self::money($nets[$i]), 'vat' => self::money($vats[$i]), 'cost' => $costs[$i]]);
            }
            Audit::log('invoice.sale', $no);

            return $inv->load('lines.product:id,code,name', 'party:id,name');
        });
    }

    // -------------------------------------------------------------- purchase
    public function purchase(array $d, ?int $userId): Invoice
    {
        return DB::transaction(function () use ($d, $userId) {
            $party = $this->party($d['party_id'], 'supplier');
            $lines = $this->cleanLines($d['lines']);
            $products = $this->stock->lock(array_column($lines, 'product_id'));

            $gross = array_map(fn ($l) => self::cents(round($l['qty'] * $l['rate'], 2)), $lines);
            $subtotal = array_sum($gross);
            $discount = self::cents($d['discount'] ?? 0);
            abort_if($discount > $subtotal, 422, 'Discount cannot exceed the subtotal.');
            $nets = array_map(fn ($g, $x) => $g - $x, $gross, self::split($discount, $gross));
            $total = array_sum($nets);
            abort_unless($total > 0, 422, 'The invoice total must be above zero.');
            $paid = self::cents($d['paid'] ?? 0);
            abort_if($paid > $total, 422, 'Paid amount cannot exceed the invoice total.');

            $no = $this->number('purchase');
            foreach ($lines as $i => $l) {
                $p = $products[$l['product_id']];
                abort_unless($p->is_active, 422, "{$p->name} is inactive.");
                $this->stock->move($p, $d['warehouse_id'], $l['qty'], self::money($nets[$i]), 'purchase', $d['date'], $no);
                $this->stock->adjust($p, $l['qty'], self::money($nets[$i]));
                $p->update(['purchase_price' => $l['rate']]);
            }
            $voucher = $this->acc->post('JV', $d['date'], [
                ['account_id' => $this->acct('inventory'), 'debit' => self::money($total)], ['account_id' => $party->account_id, 'credit' => self::money($total)],
            ], "Purchase $no", $no, $userId);
            $pay = $this->settle('CP', $party->account_id, $d['cash_account_id'] ?? null, self::money($paid), $d['date'], $no, $userId);

            $inv = Invoice::create(['invoice_no' => $no, 'type' => 'purchase', 'date' => $d['date'], 'party_id' => $party->id, 'warehouse_id' => $d['warehouse_id'],
                'subtotal' => self::money($subtotal), 'discount' => self::money($discount), 'total' => self::money($total), 'paid' => self::money($paid),
                'narration' => $d['narration'] ?? null, 'voucher_id' => $voucher->id, 'payment_voucher_id' => $pay, 'created_by' => $userId]);
            foreach ($lines as $i => $l) {
                $inv->lines()->create(['product_id' => $l['product_id'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'gross' => self::money($gross[$i]), 'net' => self::money($nets[$i]), 'cost' => self::money($nets[$i])]);
            }
            Audit::log('invoice.purchase', $no);

            return $inv->load('lines.product:id,code,name', 'party:id,name');
        });
    }

    // --------------------------------------------------------------- returns
    /** @param array<int,array{line_id:int,qty:float}> $items */
    public function returnOf(Invoice $orig, array $items, string $date, float $refund, ?int $cashAccount, ?string $narration, ?int $userId): Invoice
    {
        return DB::transaction(function () use ($orig, $items, $date, $refund, $cashAccount, $narration, $userId) {
            $orig = Invoice::whereKey($orig->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($orig->type, ['sale', 'purchase'], true) && $orig->status === 'posted', 422, 'Only a posted sale or purchase can be returned.');
            $sale = $orig->type === 'sale';
            $type = $sale ? 'sale_return' : 'purchase_return';
            $origLines = $orig->lines()->get()->keyBy('id');
            $products = $this->stock->lock($origLines->pluck('product_id')->all());
            $no = $this->number($type);

            $rows = [];
            $seen = [];
            foreach ($items as $it) {
                abort_if(isset($seen[$it['line_id']]), 422, 'A line can appear only once.');
                $seen[$it['line_id']] = true;
                $ol = $origLines->get($it['line_id']);
                abort_unless($ol, 422, 'That line does not belong to this invoice.');
                $done = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->where('l.original_line_id', $ol->id)->where('i.status', 'posted')
                    ->selectRaw('COALESCE(SUM(l.qty),0) as qty, COALESCE(SUM(l.net),0) as net, COALESCE(SUM(l.vat),0) as vat, COALESCE(SUM(l.cost),0) as cost')->first();
                $remaining = round($ol->qty - $done->qty, 3);
                abort_unless($it['qty'] > 0 && $it['qty'] <= $remaining + 0.0005, 422, "Return quantity exceeds what is left to return ($remaining).");
                $full = $it['qty'] >= $remaining - 0.0005;
                $part = fn (float $orig, float $already) => $full ? self::cents(round($orig - $already, 2)) : (int) round(self::cents($orig) * $it['qty'] / $ol->qty);
                $rows[] = ['line' => $ol, 'qty' => $it['qty'], 'net' => $part($ol->net, $done->net), 'vat' => $part($ol->vat, $done->vat), 'cost' => $part($ol->cost, $done->cost)];
            }
            abort_if(empty($rows), 422, 'Choose at least one line to return.');

            $net = array_sum(array_column($rows, 'net'));
            $vat = array_sum(array_column($rows, 'vat'));
            $cost = array_sum(array_column($rows, 'cost'));
            $total = $net + $vat;
            abort_unless($total > 0, 422, 'Nothing to return.');
            $refundC = self::cents($refund);
            abort_if($refundC > $total, 422, 'Refund cannot exceed the returned amount.');

            $partyAcct = $orig->party->account_id;
            foreach ($rows as $r) {
                $p = $products[$r['line']->product_id];
                if ($sale) {
                    $this->stock->move($p, $orig->warehouse_id, $r['qty'], self::money($r['cost']), 'sale_return', $date, $no);
                    $this->stock->adjust($p, $r['qty'], self::money($r['cost']));
                } else {
                    $this->stock->move($p, $orig->warehouse_id, -$r['qty'], -self::money($r['net']), 'purchase_return', $date, $no);
                    $this->stock->adjust($p, -$r['qty'], -self::money($r['net']));
                }
            }
            if ($sale) {
                $journal = [['account_id' => $this->acct('sales'), 'debit' => self::money($net)], ['account_id' => $partyAcct, 'credit' => self::money($total)]];
                if ($vat > 0) {
                    $journal[] = ['account_id' => $this->acct('vat'), 'debit' => self::money($vat)];
                }
                if ($cost > 0) {
                    $journal[] = ['account_id' => $this->acct('inventory'), 'debit' => self::money($cost)];
                    $journal[] = ['account_id' => $this->acct('cogs'), 'credit' => self::money($cost)];
                }
            } else {
                $journal = [['account_id' => $partyAcct, 'debit' => self::money($total)], ['account_id' => $this->acct('inventory'), 'credit' => self::money($total)]];
            }
            $voucher = $this->acc->post('JV', $date, $journal, ($sale ? 'Sale return ' : 'Purchase return ').$no, $no, $userId);
            $pay = $this->settle($sale ? 'CP' : 'CR', $partyAcct, $cashAccount, self::money($refundC), $date, $no, $userId);

            $inv = Invoice::create(['invoice_no' => $no, 'type' => $type, 'date' => $date, 'party_id' => $orig->party_id, 'warehouse_id' => $orig->warehouse_id, 'original_id' => $orig->id,
                'subtotal' => self::money($net), 'vat' => self::money($vat), 'total' => self::money($total), 'paid' => self::money($refundC), 'narration' => $narration,
                'voucher_id' => $voucher->id, 'payment_voucher_id' => $pay, 'created_by' => $userId]);
            foreach ($rows as $r) {
                $inv->lines()->create(['product_id' => $r['line']->product_id, 'original_line_id' => $r['line']->id, 'qty' => $r['qty'], 'rate' => $r['line']->rate,
                    'gross' => self::money($r['net']), 'net' => self::money($r['net']), 'vat' => self::money($r['vat']), 'cost' => $sale ? self::money($r['cost']) : self::money($r['net'])]);
            }
            Audit::log("invoice.$type", $no);

            return $inv->load('lines.product:id,code,name', 'party:id,name');
        });
    }

    // ------------------------------------------------------------------ void
    public function void(Invoice $invoice, ?int $userId): Invoice
    {
        return DB::transaction(function () use ($invoice, $userId) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($invoice->status === 'posted', 422, 'This invoice is already void.');
            abort_if(Invoice::where('original_id', $invoice->id)->where('status', 'posted')->exists(), 422, 'Void its returns first.');
            $lines = $invoice->lines()->get();
            $products = $this->stock->lock($lines->pluck('product_id')->all());
            // Sign of the stock effect the invoice had; voiding applies the opposite.
            $had = ['sale' => -1, 'purchase' => 1, 'sale_return' => 1, 'purchase_return' => -1][$invoice->type];
            foreach ($lines as $l) {
                $p = $products[$l->product_id];
                $value = in_array($invoice->type, ['sale', 'sale_return'], true) ? $l->cost : $l->net;
                $this->stock->move($p, $invoice->warehouse_id, -$had * $l->qty, -$had * $value, 'void', $invoice->date, $invoice->invoice_no);
                $this->stock->adjust($p, -$had * $l->qty, -$had * $value);
            }
            foreach ([$invoice->payment_voucher_id, $invoice->voucher_id] as $vid) {
                if ($vid) {
                    $this->acc->void(\App\Models\Voucher::findOrFail($vid), (int) $userId);
                }
            }
            $invoice->update(['status' => 'void']);
            Audit::log('invoice.void', $invoice->invoice_no);

            return $invoice;
        });
    }

    // ------------------------------------------------- transfer and damage
    public function stockDoc(string $type, array $d, ?int $userId): StockDoc
    {
        return DB::transaction(function () use ($type, $d, $userId) {
            $lines = $this->cleanLines($d['lines']);
            $products = $this->stock->lock(array_column($lines, 'product_id'));
            if ($type === 'transfer') {
                abort_if($d['to_warehouse_id'] == $d['from_warehouse_id'], 422, 'Choose two different warehouses.');
            }
            $no = ($type === 'transfer' ? 'TR' : 'DM').str_pad((string) $this->acc->next("stock_$type"), 6, '0', STR_PAD_LEFT);
            $loss = 0;
            foreach ($lines as $l) {
                $p = $products[$l['product_id']];
                if ($type === 'transfer') {
                    $this->stock->move($p, $d['from_warehouse_id'], -$l['qty'], 0, 'transfer_out', $d['date'], $no);
                    $this->stock->move($p, $d['to_warehouse_id'], $l['qty'], 0, 'transfer_in', $d['date'], $no);
                } else {
                    $cost = $this->stock->issueCost($p, $l['qty']);
                    $this->stock->move($p, $d['from_warehouse_id'], -$l['qty'], -$cost, 'damage', $d['date'], $no);
                    $this->stock->adjust($p, -$l['qty'], -$cost);
                    $loss += self::cents($cost);
                }
            }
            $voucher = null;
            if ($loss > 0) {
                $voucher = $this->acc->post('JV', $d['date'], [
                    ['account_id' => $this->acct('stockloss'), 'debit' => self::money($loss)], ['account_id' => $this->acct('inventory'), 'credit' => self::money($loss)],
                ], "Damaged stock $no", $no, $userId)->id;
            }
            $doc = StockDoc::create(['doc_no' => $no, 'type' => $type, 'date' => $d['date'], 'from_warehouse_id' => $d['from_warehouse_id'], 'to_warehouse_id' => $d['to_warehouse_id'] ?? null,
                'note' => $d['note'] ?? null, 'voucher_id' => $voucher, 'created_by' => $userId]);
            foreach ($lines as $l) {
                $doc->lines()->create(['product_id' => $l['product_id'], 'qty' => $l['qty']]);
            }
            Audit::log("stock.$type", $no);

            return $doc->load('lines.product:id,code,name');
        });
    }
}
