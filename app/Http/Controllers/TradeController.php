<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\StockDoc;
use App\Services\StockService;
use App\Services\TradeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TradeController extends Controller
{
    public function __construct(private TradeService $trade, private StockService $stock) {}

    public function index(Request $r, string $kind)
    {
        $types = $kind === 'sales' ? ['sale', 'sale_return'] : ['purchase', 'purchase_return'];
        $q = Invoice::with('party:id,name', 'warehouse:id,name')->whereIn('type', $types)->orderByDesc('date')->orderByDesc('id');
        if ($f = $r->query('from')) {
            $q->where('date', '>=', $f);
        }
        if ($t = $r->query('to')) {
            $q->where('date', '<=', $t);
        }
        if ($p = $r->query('party_id')) {
            $q->where('party_id', (int) $p);
        }
        if ($s = $r->query('search')) {
            $q->where('invoice_no', 'like', '%'.addcslashes($s, '%_\\').'%');
        }

        return $q->paginate($this->perPage($r));
    }

    public function show(Invoice $invoice)
    {
        $invoice->load('lines.product:id,code,name', 'party:id,name,mobile,address', 'warehouse:id,name');
        // Quantity still returnable per line, for the return screen.
        if (in_array($invoice->type, ['sale', 'purchase'], true)) {
            $done = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->where('i.status', 'posted')->whereIn('l.original_line_id', $invoice->lines->pluck('id'))
                ->groupBy('l.original_line_id')->selectRaw('l.original_line_id, SUM(l.qty) as qty')->pluck('qty', 'original_line_id');
            foreach ($invoice->lines as $l) {
                $l->returnable = round($l->qty - (float) ($done[$l->id] ?? 0), 3);
            }
        }

        return $invoice;
    }

    private function rules(): array
    {
        return [
            'date' => 'required|date_format:Y-m-d', 'party_id' => 'required|exists:parties,id', 'warehouse_id' => 'required|exists:warehouses,id',
            'discount' => 'nullable|numeric|min:0|max:999999999', 'vat_rate' => 'nullable|numeric|min:0|max:100',
            'paid' => 'nullable|numeric|min:0|max:999999999', 'cash_account_id' => 'nullable|exists:accounts,id', 'narration' => 'nullable|string|max:500',
            'lines' => 'required|array|min:1|max:200', 'lines.*.product_id' => 'required|exists:products,id',
            'lines.*.qty' => 'required|numeric|gt:0|max:999999999', 'lines.*.rate' => 'required|numeric|min:0|max:999999999',
        ];
    }

    public function sale(Request $r)
    {
        return response()->json($this->trade->sale($r->validate($this->rules()), $r->user()->id), 201);
    }

    public function purchase(Request $r)
    {
        return response()->json($this->trade->purchase($r->validate($this->rules()), $r->user()->id), 201);
    }

    public function returnOf(Request $r, Invoice $invoice)
    {
        $d = $r->validate([
            'date' => 'required|date_format:Y-m-d', 'refund' => 'nullable|numeric|min:0|max:999999999', 'cash_account_id' => 'nullable|exists:accounts,id', 'narration' => 'nullable|string|max:500',
            'items' => 'required|array|min:1', 'items.*.line_id' => 'required|integer', 'items.*.qty' => 'required|numeric|gt:0',
        ]);

        return response()->json($this->trade->returnOf($invoice, $d['items'], $d['date'], (float) ($d['refund'] ?? 0), $d['cash_account_id'] ?? null, $d['narration'] ?? null, $r->user()->id), 201);
    }

    public function void(Request $r, Invoice $invoice)
    {
        return $this->trade->void($invoice, $r->user()->id);
    }

    public function stockDocs(Request $r)
    {
        return StockDoc::with('from:id,name', 'to:id,name')->orderByDesc('date')->orderByDesc('id')->paginate($this->perPage($r));
    }

    public function stockDoc(Request $r)
    {
        $d = $r->validate([
            'type' => 'required|in:transfer,damage', 'date' => 'required|date_format:Y-m-d', 'from_warehouse_id' => 'required|exists:warehouses,id',
            'to_warehouse_id' => 'required_if:type,transfer|nullable|exists:warehouses,id', 'note' => 'nullable|string|max:500',
            'lines' => 'required|array|min:1|max:200', 'lines.*.product_id' => 'required|exists:products,id', 'lines.*.qty' => 'required|numeric|gt:0|max:999999999',
        ]);

        return response()->json($this->trade->stockDoc($d['type'], $d, $r->user()->id), 201);
    }

    public function stockReport(Request $r)
    {
        return $this->stock->report($r->query('warehouse_id') ? (int) $r->query('warehouse_id') : null);
    }

    /** Totals of sales / purchases (returns netted off) between two dates. */
    public function summary(Request $r, string $kind)
    {
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $from = $r->query('from', now()->startOfMonth()->toDateString());
        $to = $r->query('to', now()->toDateString());
        $types = $kind === 'sales' ? ['sale', 'sale_return'] : ['purchase', 'purchase_return'];
        $rows = DB::table('invoices as i')->join('parties as p', 'p.id', '=', 'i.party_id')->where('i.status', 'posted')->whereIn('i.type', $types)->whereBetween('i.date', [$from, $to])
            ->groupBy('i.party_id', 'p.name')
            ->selectRaw("p.name, SUM(CASE WHEN i.type IN ('sale','purchase') THEN i.total ELSE -i.total END) as total, SUM(CASE WHEN i.type IN ('sale','purchase') THEN i.paid ELSE -i.paid END) as paid")
            ->orderBy('p.name')->get()->map(fn ($x) => ['name' => $x->name, 'total' => round($x->total, 2), 'paid' => round($x->paid, 2)]);

        return ['from' => $from, 'to' => $to, 'rows' => $rows, 'total' => round($rows->sum('total'), 2), 'paid' => round($rows->sum('paid'), 2)];
    }
}
