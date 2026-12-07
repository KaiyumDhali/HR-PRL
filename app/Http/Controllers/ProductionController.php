<?php

namespace App\Http\Controllers;

use App\Models\Bom;
use App\Models\DailyProduction;
use App\Models\ProductionBatch;
use App\Services\AccountingService;
use App\Services\ProductionService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductionController extends Controller
{
    public function __construct(private ProductionService $svc, private AccountingService $acc) {}

    // ---- recipes ----
    public function boms(Request $r)
    {
        return Bom::with('product:id,code,name')->withCount('lines')->orderByDesc('id')->paginate($this->perPage($r));
    }

    public function bom(Bom $bom)
    {
        return $bom->load('product:id,code,name', 'lines.product:id,code,name');
    }

    /** Create or replace the recipe of a product. */
    public function saveBom(Request $r)
    {
        $d = $r->validate([
            'product_id' => 'required|exists:products,id', 'quantity' => 'required|numeric|gt:0|max:999999999', 'note' => 'nullable|string|max:500',
            'lines' => 'required|array|min:1|max:100', 'lines.*.product_id' => 'required|exists:products,id', 'lines.*.quantity' => 'required|numeric|gt:0|max:999999999', 'lines.*.kind' => 'required|in:consume,wastage',
        ]);
        $seen = [];
        foreach ($d['lines'] as $l) {
            abort_if($l['product_id'] == $d['product_id'], 422, 'A product cannot be an ingredient of itself.');
            abort_if(isset($seen[$l['product_id'].$l['kind']]), 422, 'An ingredient can appear only once per kind.');
            $seen[$l['product_id'].$l['kind']] = true;
        }

        return response()->json(DB::transaction(function () use ($d) {
            $bom = Bom::updateOrCreate(['product_id' => $d['product_id']], ['quantity' => $d['quantity'], 'note' => $d['note'] ?? null]);
            $bom->lines()->delete();
            $bom->lines()->createMany($d['lines']);
            Audit::log('bom.save', "#{$bom->product_id}");

            return $bom->load('lines.product:id,code,name');
        }), 201);
    }

    public function deleteBom(Bom $bom)
    {
        $bom->delete(); // batches keep their own material lines
        Audit::log('bom.delete', "#{$bom->product_id}");

        return response()->noContent();
    }

    // ---- batches ----
    public function batches(Request $r)
    {
        $q = ProductionBatch::with('product:id,code,name', 'warehouse:id,name')->orderByDesc('date')->orderByDesc('id');
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($s = $r->query('search')) {
            $q->where('batch_no', 'like', '%'.addcslashes($s, '%_\\').'%');
        }

        return $q->paginate($this->perPage($r));
    }

    public function batch(ProductionBatch $batch)
    {
        return $batch->load('product:id,code,name', 'warehouse:id,name', 'lines.product:id,code,name,stock_qty', 'productOrder:id,order_number');
    }

    public function requestBatch(Request $r)
    {
        $d = $r->validate([
            'date' => 'required|date_format:Y-m-d', 'warehouse_id' => 'required|exists:warehouses,id', 'product_id' => 'required|exists:products,id', 'planned_qty' => 'required|numeric|gt:0|max:999999999',
            'product_order_id' => 'nullable|exists:product_orders,id', 'remarks' => 'nullable|string|max:500',
            'lines' => 'nullable|array|min:1|max:100', 'lines.*.product_id' => 'required|exists:products,id', 'lines.*.qty' => 'required|numeric|gt:0|max:999999999',
        ]);

        return response()->json($this->svc->request($d, $r->user()->id), 201);
    }

    public function addMaterial(Request $r, ProductionBatch $batch)
    {
        $d = $r->validate(['product_id' => 'required|exists:products,id', 'qty' => 'required|numeric|gt:0|max:999999999']);

        return $this->svc->addMaterial($batch, $d['product_id'], $d['qty']);
    }

    /** Approval is an admin decision, so the person who requested cannot also release the stock. */
    public function approve(Request $r, ProductionBatch $batch)
    {
        abort_unless($r->user()->role === 'admin', 403, 'Only an admin can approve a production batch.');

        return $this->svc->transition($batch, ['requested'], 'approved', ['approved_by' => $r->user()->id]);
    }

    public function cancel(ProductionBatch $batch)
    {
        return $this->svc->transition($batch, ['requested', 'approved'], 'cancelled');
    }

    public function complete(Request $r, ProductionBatch $batch)
    {
        $d = $r->validate([
            'date' => 'required|date_format:Y-m-d', 'produced_qty' => 'required|numeric|gt:0|max:999999999', 'used' => 'nullable|array', 'used.*' => 'numeric|min:0|max:999999999',
            'extra_cost' => 'nullable|numeric|min:0|max:999999999', 'extra_cost_account_id' => 'nullable|exists:accounts,id',
        ]);

        return $this->svc->complete($batch, (float) $d['produced_qty'], $d['used'] ?? [], (float) ($d['extra_cost'] ?? 0), $d['extra_cost_account_id'] ?? null, $d['date'], $r->user()->id);
    }

    public function reverse(Request $r, ProductionBatch $batch)
    {
        return $this->svc->reverse($batch, $r->user()->id);
    }

    public function costSheet(ProductionBatch $batch)
    {
        return $this->svc->costSheet($batch);
    }

    /** Finished quantity and cost per product between two dates. */
    public function summary(Request $r)
    {
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $rows = DB::table('production_batches as b')->join('products as p', 'p.id', '=', 'b.product_id')->where('b.status', 'completed')
            ->whereBetween('b.date', [$r->query('from', '0000-01-01'), $r->query('to', '9999-12-31')])->groupBy('b.product_id', 'p.code', 'p.name')
            ->selectRaw('p.code, p.name, COUNT(*) as batches, SUM(b.produced_qty) as qty, SUM(b.total_cost) as cost')->orderBy('p.name')->get()
            ->map(fn ($x) => ['code' => $x->code, 'name' => $x->name, 'batches' => (int) $x->batches, 'qty' => round($x->qty, 3), 'cost' => round($x->cost, 2), 'unit_cost' => $x->qty > 0 ? round($x->cost / $x->qty, 2) : 0]);

        return ['rows' => $rows, 'total_cost' => round($rows->sum('cost'), 2)];
    }

    // ---- daily production log (information only; stock moves only through batches) ----
    public function daily(Request $r)
    {
        $q = DailyProduction::with('product:id,code,name')->orderByDesc('date')->orderByDesc('id');
        if ($f = $r->query('from')) {
            $q->where('date', '>=', $f);
        }
        if ($t = $r->query('to')) {
            $q->where('date', '<=', $t);
        }
        if ($p = $r->query('product_id')) {
            $q->where('product_id', (int) $p);
        }

        return $q->paginate($this->perPage($r));
    }

    public function storeDaily(Request $r)
    {
        $d = $r->validate(['date' => 'required|date_format:Y-m-d', 'product_id' => 'required|exists:products,id', 'quantity' => 'required|numeric|gt:0|max:999999999', 'note' => 'nullable|string|max:250']);
        $no = 'DP'.str_pad((string) $this->acc->next('daily_production'), 6, '0', STR_PAD_LEFT);

        return response()->json(DailyProduction::create($d + ['production_no' => $no, 'created_by' => $r->user()->id])->load('product:id,code,name'), 201);
    }

    public function deleteDaily(DailyProduction $daily)
    {
        $daily->delete();

        return response()->noContent();
    }
}
