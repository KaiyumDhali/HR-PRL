<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Party;
use App\Models\ServiceContract;
use App\Models\ServiceVisit;
use App\Services\TradeService;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ServiceController extends Controller
{
    public function __construct(private TradeService $trade) {}

    public function contracts(Request $r)
    {
        $q = ServiceContract::with('party:id,name,mobile', 'product:id,code,name')->withCount(['visits', 'visits as done_count' => fn ($v) => $v->where('status', 'done')])->orderByDesc('start_date')->orderByDesc('id');
        if ($s = $r->query('search')) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->whereHas('party', fn ($p) => $p->where('name', 'like', $like));
        }

        return $q->paginate($this->perPage($r));
    }

    public function contract(ServiceContract $contract)
    {
        return $contract->load('party:id,name,mobile', 'product:id,code,name', 'visits');
    }

    public function storeContract(Request $r)
    {
        $d = $r->validate([
            'party_id' => 'required|exists:parties,id', 'product_id' => 'required|exists:products,id', 'invoice_id' => 'nullable|exists:invoices,id',
            'service_type' => 'required|in:free,paid', 'start_date' => 'required|date_format:Y-m-d', 'end_date' => 'required|date_format:Y-m-d|after:start_date',
            'quantity' => 'required|integer|min:1|max:10000', 'location' => 'nullable|string|max:500', 'description' => 'nullable|string|max:1000',
            'visits' => 'nullable|integer|min:1|max:60',          // evenly spaced visits ...
            'visit_dates' => 'nullable|array|max:60', 'visit_dates.*' => 'date_format:Y-m-d', // ... or explicit dates
        ]);
        abort_unless(Party::where('id', $d['party_id'])->where('kind', 'customer')->exists(), 422, 'Choose a customer.');
        if (! empty($d['invoice_id'])) {
            $inv = Invoice::findOrFail($d['invoice_id']);
            abort_unless($inv->type === 'sale' && $inv->status === 'posted' && $inv->party_id == $d['party_id'], 422, 'The invoice must be a posted sale to this customer.');
        }
        $start = Carbon::parse($d['start_date']);
        $end = Carbon::parse($d['end_date']);
        if (! empty($d['visit_dates'])) {
            $dates = collect($d['visit_dates'])->unique()->sort()->values();
            abort_if($dates->first() < $d['start_date'] || $dates->last() > $d['end_date'], 422, 'Visit dates must fall within the contract period.');
        } else {
            abort_unless(! empty($d['visits']), 422, 'Give a number of visits or the visit dates.');
            $span = $start->diffInDays($end);
            $dates = collect(range(1, $d['visits']))->map(fn ($i) => $start->copy()->addDays((int) round($span * $i / ($d['visits'] + 1)))->toDateString());
        }

        return response()->json(DB::transaction(function () use ($d, $dates, $r) {
            $c = ServiceContract::create(collect($d)->only(['party_id', 'product_id', 'invoice_id', 'service_type', 'start_date', 'end_date', 'quantity', 'location', 'description'])->all() + ['created_by' => $r->user()->id]);
            foreach ($dates->values() as $i => $date) {
                $c->visits()->create(['number' => $i + 1, 'due_date' => $date]);
            }
            Audit::log('service.contract', "#{$c->id}");

            return $c->load('visits');
        }), 201);
    }

    public function destroyContract(ServiceContract $contract)
    {
        abort_if($contract->visits()->where('status', 'done')->exists(), 422, 'This contract has completed visits and cannot be deleted.');
        $contract->delete();

        return response()->noContent();
    }

    /** Visits filtered by status and due-date range. */
    public function visits(Request $r)
    {
        $q = ServiceVisit::with('contract.party:id,name,mobile', 'contract.product:id,code,name')->orderBy('due_date');
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($f = $r->query('from')) {
            $q->where('due_date', '>=', $f);
        }
        if ($t = $r->query('to')) {
            $q->where('due_date', '<=', $t);
        }
        if ($r->boolean('overdue')) {
            $q->where('status', 'pending')->where('due_date', '<', now()->toDateString());
        }

        return $q->paginate($this->perPage($r));
    }

    /** Mark a visit done; optionally bill parts/charges as a normal sale invoice. */
    public function complete(Request $r, ServiceVisit $visit)
    {
        $d = $r->validate([
            'actual_date' => 'required|date_format:Y-m-d', 'technician' => 'required|string|max:100', 'technician_mobile' => 'nullable|string|max:20', 'remarks' => 'nullable|string|max:1000',
            'invoice' => 'nullable|array',
            'invoice.warehouse_id' => 'required_with:invoice|exists:warehouses,id', 'invoice.vat_rate' => 'nullable|numeric|min:0|max:100', 'invoice.discount' => 'nullable|numeric|min:0',
            'invoice.paid' => 'nullable|numeric|min:0', 'invoice.cash_account_id' => 'nullable|exists:accounts,id',
            'invoice.lines' => 'required_with:invoice|array|min:1', 'invoice.lines.*.product_id' => 'required|exists:products,id', 'invoice.lines.*.qty' => 'required|numeric|gt:0', 'invoice.lines.*.rate' => 'required|numeric|min:0',
        ]);

        return DB::transaction(function () use ($d, $visit, $r) {
            $visit = ServiceVisit::whereKey($visit->id)->lockForUpdate()->firstOrFail();
            abort_unless($visit->status === 'pending', 422, 'This visit is already completed.');
            $contract = $visit->contract;
            $invoiceId = null;
            if (! empty($d['invoice'])) {
                $inv = $this->trade->sale($d['invoice'] + ['date' => $d['actual_date'], 'party_id' => $contract->party_id, 'narration' => "Service visit #{$visit->number} of contract #{$contract->id}"], $r->user()->id);
                $invoiceId = $inv->id;
            }
            $visit->update(['status' => 'done', 'actual_date' => $d['actual_date'], 'technician' => $d['technician'], 'technician_mobile' => $d['technician_mobile'] ?? null, 'remarks' => $d['remarks'] ?? null, 'invoice_id' => $invoiceId]);
            Audit::log('service.visit', "#{$visit->id}");

            return $visit->load('invoice:id,invoice_no');
        });
    }

    /** Re-open a visit. Not allowed once it has been billed. */
    public function reopen(ServiceVisit $visit)
    {
        abort_unless($visit->status === 'done', 422, 'This visit is not completed.');
        abort_if($visit->invoice_id && Invoice::where('id', $visit->invoice_id)->where('status', 'posted')->exists(), 422, 'This visit was billed; void the invoice first.');
        $visit->update(['status' => 'pending', 'actual_date' => null, 'invoice_id' => null]);

        return $visit;
    }
}
