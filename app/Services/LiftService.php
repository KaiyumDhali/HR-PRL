<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\LiftBill;
use App\Models\LiftBillPayment;
use App\Models\LiftContract;
use App\Models\LiftJob;
use App\Models\LiftUnit;
use App\Models\Party;
use App\Models\Voucher;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Lift AMC contracts, service jobs and bills, posted to the same books as everything else. */
class LiftService
{
    public function __construct(private AccountingService $acc, private StockService $stock) {}

    private static function cents(float $v): int
    {
        return (int) round($v * 100);
    }

    private function acct(string $key): int
    {
        return Account::where('group_id', AccountGroup::where('system_key', $key)->firstOrFail()->id)->where('is_active', true)->orderBy('id')->firstOrFail()->id;
    }

    private function customer(int $id): Party
    {
        $p = Party::findOrFail($id);
        abort_unless($p->kind === 'customer' && $p->is_active, 422, 'Choose an active customer.');

        return $p;
    }

    private function no(string $prefix, string $seq): string
    {
        return $prefix.str_pad((string) $this->acc->next($seq), 6, '0', STR_PAD_LEFT);
    }

    // -------------------------------------------------------------- contracts
    public function createContract(array $d, array $unitIds, ?int $userId): LiftContract
    {
        $unitIds = array_values(array_unique(array_map('intval', $unitIds)));
        abort_if(empty($unitIds), 422, 'Choose at least one lift.');
        $this->customer($d['party_id']);
        abort_unless(LiftUnit::whereIn('id', $unitIds)->where('party_id', $d['party_id'])->where('is_active', true)->count() === count($unitIds), 422, 'Every lift must belong to this customer and be active.');
        // A lift can sit in only one running contract for the same period.
        $clash = LiftContract::where('status', 'active')->where('start_date', '<=', $d['end_date'])->where('end_date', '>=', $d['start_date'])
            ->whereHas('units', fn ($u) => $u->whereIn('lift_units.id', $unitIds))->exists();
        abort_if($clash, 422, 'One of these lifts is already under an active contract in that period.');

        return DB::transaction(function () use ($d, $unitIds, $userId) {
            $c = LiftContract::create(['contract_no' => $this->no('AMC', 'lift_contract'), 'party_id' => $d['party_id'], 'start_date' => $d['start_date'], 'end_date' => $d['end_date'],
                'billing_cycle' => $d['billing_cycle'], 'fee_per_cycle' => $d['fee_per_cycle'], 'visits_per_year' => $d['visits_per_year'] ?? 0,
                'next_bill_date' => $d['start_date'], 'terms' => $d['terms'] ?? null, 'created_by' => $userId]);
            $c->units()->sync($unitIds);
            $this->scheduleVisits($c, $unitIds, $userId);
            Audit::log('lift.contract', $c->contract_no);

            return $c->load('units:id,lift_code,site_name');
        });
    }

    /** Evenly spaced routine visits for every lift across the contract. */
    private function scheduleVisits(LiftContract $c, array $unitIds, ?int $userId): void
    {
        $perYear = (int) $c->visits_per_year;
        if ($perYear <= 0) {
            return;
        }
        $start = Carbon::parse($c->start_date);
        $end = Carbon::parse($c->end_date);
        $interval = 365 / $perYear;
        $n = (int) floor(($start->diffInDays($end) + 1) / $interval);
        for ($i = 0; $i < $n; $i++) {
            $date = $start->copy()->addDays((int) round($interval * ($i + 0.5)));
            if ($date->gt($end)) {
                break;
            }
            foreach ($unitIds as $unitId) {
                LiftJob::create(['job_no' => $this->no('LSJ', 'lift_job'), 'lift_unit_id' => $unitId, 'party_id' => $c->party_id, 'contract_id' => $c->id, 'job_type' => 'amc_visit',
                    'scheduled_date' => $date->toDateString(), 'problem' => "AMC routine visit ({$c->contract_no})", 'created_by' => $userId]);
            }
        }
    }

    public function cancelContract(LiftContract $c): LiftContract
    {
        return DB::transaction(function () use ($c) {
            $c = LiftContract::whereKey($c->id)->lockForUpdate()->firstOrFail();
            abort_unless($c->status === 'active', 422, 'The contract is not active.');
            $c->update(['status' => 'cancelled']);
            LiftJob::where('contract_id', $c->id)->where('status', 'scheduled')->where('job_type', 'amc_visit')->update(['status' => 'cancelled']);
            Audit::log('lift.contract_cancel', $c->contract_no);

            return $c;
        });
    }

    /** Bill the next period of a contract. The last period is prorated by days. */
    public function billContract(LiftContract $c, string $billDate, ?int $userId): LiftBill
    {
        return DB::transaction(function () use ($c, $billDate, $userId) {
            $c = LiftContract::whereKey($c->id)->lockForUpdate()->firstOrFail();
            abort_unless($c->status === 'active', 422, 'The contract is not active.');
            $from = Carbon::parse($c->next_bill_date);
            $end = Carbon::parse($c->end_date);
            abort_if(! $c->next_bill_date || $from->gt($end), 422, 'Every period of this contract has been billed.');
            $fullTo = $from->copy()->addMonthsNoOverflow(LiftContract::CYCLE_MONTHS[$c->billing_cycle])->subDay();
            $to = $fullTo->gt($end) ? $end->copy() : $fullTo;
            $amount = $c->fee_per_cycle;
            if ($to->lt($fullTo)) {
                $amount = round($amount * ($from->diffInDays($to) + 1) / ($from->diffInDays($fullTo) + 1), 2);
            }
            $bill = $this->makeBill(['bill_date' => $billDate, 'party_id' => $c->party_id, 'bill_type' => 'amc', 'contract_id' => $c->id, 'period_from' => $from->toDateString(),
                'period_to' => $to->toDateString(), 'service_amount' => $amount, 'parts_amount' => 0, 'discount' => 0, 'remarks' => "AMC {$c->contract_no}: {$from->toDateString()} to {$to->toDateString()}"], $userId);
            $c->update(['next_bill_date' => $to->copy()->addDay()->toDateString()]);

            return $bill;
        });
    }

    // -------------------------------------------------------------------- jobs
    public function createJob(array $d, ?int $userId): LiftJob
    {
        $unit = LiftUnit::where('id', $d['lift_unit_id'])->where('is_active', true)->first();
        abort_unless($unit, 422, 'The lift was not found or is inactive.');
        if (! empty($d['contract_id'])) {
            abort_unless(LiftContract::where('id', $d['contract_id'])->where('party_id', $unit->party_id)->exists(), 422, 'The contract belongs to another customer.');
        }

        return LiftJob::create(['job_no' => $this->no('LSJ', 'lift_job'), 'lift_unit_id' => $unit->id, 'party_id' => $unit->party_id, 'contract_id' => $d['contract_id'] ?? null, 'job_type' => $d['job_type'],
            'scheduled_date' => $d['scheduled_date'], 'technician_name' => $d['technician_name'] ?? null, 'technician_mobile' => $d['technician_mobile'] ?? null, 'problem' => $d['problem'] ?? null, 'created_by' => $userId]);
    }

    /** Complete a job. Parts leave stock at average cost (cost of goods sold); billable jobs also price them. */
    public function completeJob(LiftJob $job, array $d, array $parts, ?int $userId): LiftJob
    {
        return DB::transaction(function () use ($job, $d, $parts, $userId) {
            $job = LiftJob::whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_unless($job->status === 'scheduled', 422, 'This job is already completed or cancelled.');
            $billable = (bool) ($d['is_billable'] ?? false);
            $charge = $billable ? (float) ($d['service_charge'] ?? 0) : 0.0;
            $products = $this->stock->lock(array_column($parts, 'product_id'));
            $seen = [];
            $partsTotal = $costTotal = 0;
            foreach ($parts as $p) {
                abort_if(isset($seen[$p['product_id'].'-'.$p['warehouse_id']]), 422, 'A part can appear only once per warehouse.');
                $seen[$p['product_id'].'-'.$p['warehouse_id']] = true;
                $product = $products[$p['product_id']];
                $qty = (float) $p['quantity'];
                $cost = $this->stock->issueCost($product, $qty);
                $this->stock->move($product, (int) $p['warehouse_id'], -$qty, -$cost, 'job_part', $d['completed_date'], $job->job_no);
                $this->stock->adjust($product, -$qty, -$cost);
                $price = $billable ? (float) ($p['unit_price'] ?? 0) : 0.0;
                $total = round($qty * $price, 2);
                $job->parts()->create(['product_id' => $product->id, 'warehouse_id' => $p['warehouse_id'], 'quantity' => $qty, 'unit_price' => $price, 'cost' => $cost, 'total_amount' => $total]);
                $partsTotal += self::cents($total);
                $costTotal += self::cents($cost);
            }
            $voucher = null;
            if ($costTotal > 0) {
                $voucher = $this->acc->post('JV', $d['completed_date'], [['account_id' => $this->acct('cogs'), 'debit' => $costTotal / 100], ['account_id' => $this->acct('inventory'), 'credit' => $costTotal / 100]],
                    "Parts used {$job->job_no}", $job->job_no, $userId)->id;
            }
            $job->update(['status' => 'completed', 'completed_date' => $d['completed_date'], 'work_done' => $d['work_done'] ?? null, 'technician_name' => $d['technician_name'] ?? $job->technician_name,
                'technician_mobile' => $d['technician_mobile'] ?? $job->technician_mobile, 'is_billable' => $billable, 'service_charge' => $charge, 'parts_total' => $partsTotal / 100, 'parts_voucher_id' => $voucher]);
            Audit::log('lift.job_complete', $job->job_no);

            return $job->load('parts.product:id,code,name');
        });
    }

    public function cancelJob(LiftJob $job): LiftJob
    {
        return DB::transaction(function () use ($job) {
            $job = LiftJob::whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_unless($job->status === 'scheduled', 422, 'Only a scheduled job can be cancelled.');
            $job->update(['status' => 'cancelled']);

            return $job;
        });
    }

    public function billJob(LiftJob $job, string $billDate, float $discount, ?int $userId): LiftBill
    {
        return DB::transaction(function () use ($job, $billDate, $discount, $userId) {
            $job = LiftJob::whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_unless($job->status === 'completed' && $job->is_billable, 422, 'Only a completed billable job can be billed.');
            abort_if($job->bill_id, 422, 'This job has already been billed.');
            abort_if($discount < 0 || $discount > round($job->service_charge + $job->parts_total, 2), 422, 'The discount is not valid.');
            $bill = $this->makeBill(['bill_date' => $billDate, 'party_id' => $job->party_id, 'bill_type' => 'job', 'job_id' => $job->id, 'service_amount' => $job->service_charge,
                'parts_amount' => $job->parts_total, 'discount' => $discount, 'remarks' => "Service job {$job->job_no}"], $userId);
            $job->update(['bill_id' => $bill->id]);

            return $bill;
        });
    }

    // ------------------------------------------------------------------- bills
    private function makeBill(array $b, ?int $userId): LiftBill
    {
        $total = self::cents($b['service_amount']) + self::cents($b['parts_amount']) - self::cents($b['discount']);
        abort_unless($total > 0, 422, 'The bill total must be above zero.');
        $party = $this->customer($b['party_id']);
        $no = $this->no('LSB', 'lift_bill');
        $voucher = $this->acc->post('JV', $b['bill_date'], [['account_id' => $party->account_id, 'debit' => $total / 100], ['account_id' => $this->acct('service'), 'credit' => $total / 100]],
            "Lift bill $no", $no, $userId);

        return LiftBill::create($b + ['bill_no' => $no, 'total_amount' => $total / 100, 'voucher_id' => $voucher->id, 'created_by' => $userId]);
    }

    public function pay(LiftBill $bill, float $amount, int $cashAccount, string $date, ?string $remarks, ?int $userId): LiftBillPayment
    {
        return DB::transaction(function () use ($bill, $amount, $cashAccount, $date, $remarks, $userId) {
            $bill = LiftBill::whereKey($bill->id)->lockForUpdate()->firstOrFail();
            abort_if($bill->status === 'cancelled', 422, 'A cancelled bill cannot be paid.');
            $due = round($bill->total_amount - $bill->paid_amount, 2);
            abort_unless($amount > 0 && $amount <= $due + 0.005, 422, "The amount is not valid. Due: $due");
            abort_unless(Account::where('id', $cashAccount)->whereHas('group', fn ($g) => $g->whereIn('system_key', ['cash', 'bank']))->exists(), 422, 'Choose a cash or bank account.');
            $v = $this->acc->post('CR', $date, [['account_id' => $cashAccount, 'debit' => $amount], ['account_id' => $bill->party->account_id, 'credit' => $amount]], "Received for {$bill->bill_no}", $bill->bill_no, $userId);
            $payment = $bill->payments()->create(['payment_date' => $date, 'amount' => $amount, 'voucher_id' => $v->id, 'remarks' => $remarks]);
            $paid = round($bill->paid_amount + $amount, 2);
            $bill->update(['paid_amount' => $paid, 'status' => abs($paid - $bill->total_amount) < 0.005 ? 'paid' : 'partial']);
            Audit::log('lift.bill_pay', $bill->bill_no);

            return $payment;
        });
    }

    /** Cancel an unpaid bill (void its voucher). An AMC bill can be cancelled only if it is the contract's latest. */
    public function cancelBill(LiftBill $bill, ?int $userId): LiftBill
    {
        return DB::transaction(function () use ($bill, $userId) {
            $bill = LiftBill::whereKey($bill->id)->lockForUpdate()->firstOrFail();
            abort_unless($bill->status === 'unpaid' && $bill->paid_amount == 0, 422, 'Only an unpaid bill can be cancelled.');
            if ($bill->bill_type === 'amc') {
                $contract = LiftContract::whereKey($bill->contract_id)->lockForUpdate()->firstOrFail();
                abort_unless((int) LiftBill::where('contract_id', $contract->id)->where('status', '!=', 'cancelled')->max('id') === $bill->id, 422, 'Only the latest bill of a contract can be cancelled.');
                $contract->update(['next_bill_date' => $bill->period_from]);
            }
            $this->acc->void(Voucher::findOrFail($bill->voucher_id), (int) $userId);
            $bill->update(['status' => 'cancelled']);
            if ($bill->bill_type === 'job' && $bill->job_id) {
                LiftJob::where('id', $bill->job_id)->update(['bill_id' => null]);
            }
            Audit::log('lift.bill_cancel', $bill->bill_no);

            return $bill;
        });
    }
}
