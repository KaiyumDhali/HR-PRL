<?php

namespace App\Http\Controllers;

use App\Models\Party;
use App\Models\SalesOrder;
use App\Services\AccountingService;
use App\Services\TradeService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function __construct(private AccountingService $acc, private TradeService $trade) {}

    private function rules(): array
    {
        return [
            'party_id' => 'required|exists:parties,id', 'order_date' => 'required|date_format:Y-m-d', 'delivery_date' => 'nullable|date_format:Y-m-d|after_or_equal:order_date',
            'remarks' => 'nullable|string|max:500', 'lines' => 'required|array|min:1|max:200', 'lines.*.product_id' => 'required|exists:products,id',
            'lines.*.qty' => 'required|numeric|gt:0|max:999999999', 'lines.*.rate' => 'required|numeric|min:0|max:999999999', 'lines.*.discount' => 'nullable|numeric|min:0|max:999999999',
        ];
    }

    private function fill(SalesOrder $o, array $d): void
    {
        $seen = [];
        foreach ($d['lines'] as $l) {
            abort_if(isset($seen[$l['product_id']]), 422, 'A product can appear only once per order.');
            abort_if(($l['discount'] ?? 0) > $l['qty'] * $l['rate'], 422, 'A line discount cannot exceed the line amount.');
            $seen[$l['product_id']] = true;
        }
        $o->lines()->delete();
        $o->lines()->createMany(array_map(fn ($l) => ['product_id' => $l['product_id'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'discount' => $l['discount'] ?? 0], $d['lines']));
    }

    public function index(Request $r)
    {
        $q = SalesOrder::with('party:id,name')->withSum('lines as qty', 'qty')->orderByDesc('order_date')->orderByDesc('id');
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($f = $r->query('from')) {
            $q->where('order_date', '>=', $f);
        }
        if ($t = $r->query('to')) {
            $q->where('order_date', '<=', $t);
        }
        if ($s = $r->query('search')) {
            $q->where('order_no', 'like', '%'.addcslashes($s, '%_\\').'%');
        }

        return $q->paginate($this->perPage($r));
    }

    public function show(SalesOrder $order)
    {
        return $order->load('lines.product:id,code,name,stock_qty', 'party:id,name,mobile,address', 'invoice:id,invoice_no');
    }

    public function store(Request $r)
    {
        $d = $r->validate($this->rules());
        abort_unless(Party::where('id', $d['party_id'])->where('kind', 'customer')->where('is_active', true)->exists(), 422, 'Choose an active customer.');

        return response()->json(DB::transaction(function () use ($d, $r) {
            $no = 'ORD'.str_pad((string) $this->acc->next('sales_order'), 6, '0', STR_PAD_LEFT);
            $o = SalesOrder::create(['order_no' => $no, 'party_id' => $d['party_id'], 'order_date' => $d['order_date'], 'delivery_date' => $d['delivery_date'] ?? null, 'remarks' => $d['remarks'] ?? null, 'created_by' => $r->user()->id]);
            $this->fill($o, $d);
            Audit::log('order.create', $no);

            return $o->load('lines.product:id,code,name');
        }), 201);
    }

    public function update(Request $r, SalesOrder $order)
    {
        $d = $r->validate($this->rules());

        return DB::transaction(function () use ($d, $order) {
            $order = SalesOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === 'pending', 422, 'Only a pending order can be edited.');
            abort_unless(Party::where('id', $d['party_id'])->where('kind', 'customer')->exists(), 422, 'Choose a customer.');
            $order->update(['party_id' => $d['party_id'], 'order_date' => $d['order_date'], 'delivery_date' => $d['delivery_date'] ?? null, 'remarks' => $d['remarks'] ?? null]);
            $this->fill($order, $d);

            return $order->load('lines.product:id,code,name');
        });
    }

    private function move(SalesOrder $order, array $from, string $to): SalesOrder
    {
        return DB::transaction(function () use ($order, $from, $to) {
            $order = SalesOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($order->status, $from, true), 422, "The order is {$order->status}; this action is not allowed.");
            $order->update(['status' => $to]);
            Audit::log("order.$to", $order->order_no);

            return $order;
        });
    }

    public function approve(SalesOrder $order)
    {
        return $this->move($order, ['pending'], 'approved');
    }

    public function cancel(SalesOrder $order)
    {
        return $this->move($order, ['pending', 'approved'], 'cancelled');
    }

    /** Turn an approved order into a sale invoice, once. */
    public function invoice(Request $r, SalesOrder $order)
    {
        $d = $r->validate([
            'date' => 'required|date_format:Y-m-d', 'warehouse_id' => 'required|exists:warehouses,id', 'vat_rate' => 'nullable|numeric|min:0|max:100',
            'paid' => 'nullable|numeric|min:0|max:999999999', 'cash_account_id' => 'nullable|exists:accounts,id', 'narration' => 'nullable|string|max:500',
        ]);

        return response()->json(DB::transaction(function () use ($d, $order, $r) {
            $order = SalesOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === 'approved', 422, 'Only an approved order can be invoiced.');
            $lines = $order->lines()->get();
            $invoice = $this->trade->sale($d + [
                'party_id' => $order->party_id, 'discount' => $lines->sum('discount'), 'narration' => $d['narration'] ?? "Order {$order->order_no}",
                'lines' => $lines->map(fn ($l) => ['product_id' => $l->product_id, 'qty' => $l->qty, 'rate' => $l->rate])->all(),
            ], $r->user()->id);
            $order->update(['status' => 'invoiced', 'invoice_id' => $invoice->id]);
            Audit::log('order.invoiced', "{$order->order_no} -> {$invoice->invoice_no}");

            return $invoice;
        }), 201);
    }

    /** Open (pending + approved) demand per product against current stock. */
    public function summary(Request $r)
    {
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $from = $r->query('from', '0000-01-01');
        $to = $r->query('to', '9999-12-31');
        $rows = DB::table('sales_order_lines as l')->join('sales_orders as o', 'o.id', '=', 'l.sales_order_id')->join('products as p', 'p.id', '=', 'l.product_id')
            ->whereIn('o.status', ['pending', 'approved'])->whereBetween('o.order_date', [$from, $to])
            ->groupBy('l.product_id', 'p.code', 'p.name', 'p.stock_qty')
            ->selectRaw('p.code, p.name, COUNT(DISTINCT o.id) as orders, SUM(l.qty) as ordered, p.stock_qty')->orderBy('p.name')->get()
            ->map(fn ($x) => ['code' => $x->code, 'name' => $x->name, 'orders' => (int) $x->orders, 'ordered' => round($x->ordered, 3), 'stock' => round($x->stock_qty, 3), 'short' => max(round($x->ordered - $x->stock_qty, 3), 0)]);

        return ['rows' => $rows];
    }
}
