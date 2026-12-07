<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Bom;
use App\Models\ProductionBatch;
use App\Models\ProductOrder;
use App\Models\Voucher;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Production batches: request -> approve -> complete. Materials leave stock and the finished
 * product enters stock at the real cost of the materials (plus an optional capitalised extra cost).
 */
class ProductionService
{
    public function __construct(private AccountingService $acc, private StockService $stock) {}

    private static function cents(float $v): int
    {
        return (int) round($v * 100);
    }

    /** Material lines needed for $qty of the finished product, scaled from its recipe. */
    public function scaled(Bom $bom, float $qty): array
    {
        return $bom->lines()->where('kind', 'consume')->get()->map(fn ($l) => [
            'product_id' => $l->product_id, 'qty' => round($l->quantity * $qty / $bom->quantity, 3),
        ])->all();
    }

    public function request(array $d, ?int $userId): ProductionBatch
    {
        return DB::transaction(function () use ($d, $userId) {
            $bom = Bom::where('product_id', $d['product_id'])->first();
            $lines = $d['lines'] ?? ($bom ? $this->scaled($bom, $d['planned_qty']) : []);
            abort_if(empty($lines), 422, 'This product has no recipe; add material lines or create a recipe first.');
            $this->checkLines($lines, $d['product_id']);
            if (! empty($d['product_order_id'])) {
                $po = ProductOrder::whereKey($d['product_order_id'])->lockForUpdate()->firstOrFail();
                abort_unless(in_array($po->status, ['confirmed', 'in_production'], true), 422, 'The production order must be confirmed first.');
                if ($po->status === 'confirmed') {
                    $po->update(['status' => 'in_production']);
                }
            }
            $no = 'BAT'.str_pad((string) $this->acc->next('production_batch'), 6, '0', STR_PAD_LEFT);
            $b = ProductionBatch::create(['batch_no' => $no, 'date' => $d['date'], 'warehouse_id' => $d['warehouse_id'], 'product_id' => $d['product_id'], 'bom_id' => $bom?->id,
                'product_order_id' => $d['product_order_id'] ?? null, 'planned_qty' => $d['planned_qty'], 'remarks' => $d['remarks'] ?? null, 'requested_by' => $userId]);
            $b->lines()->createMany($lines);
            Audit::log('production.request', $no);

            return $b->load('lines.product:id,code,name');
        });
    }

    private function checkLines(array $lines, int $productId): void
    {
        $seen = [];
        foreach ($lines as $l) {
            abort_if($l['product_id'] == $productId, 422, 'A product cannot be a material of itself.');
            abort_if(isset($seen[$l['product_id']]), 422, 'A material can appear only once.');
            abort_unless($l['qty'] > 0, 422, 'Material quantities must be above zero.');
            $seen[$l['product_id']] = true;
        }
    }

    public function addMaterial(ProductionBatch $batch, int $productId, float $qty): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $productId, $qty) {
            $batch = ProductionBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($batch->status, ['requested', 'approved'], true), 422, 'Materials can only be added before completion.');
            abort_if($productId == $batch->product_id, 422, 'A product cannot be a material of itself.');
            $line = $batch->lines()->where('product_id', $productId)->first();
            $line ? $line->update(['qty' => $line->qty + $qty]) : $batch->lines()->create(['product_id' => $productId, 'qty' => $qty]);
            // New material needs a fresh sign-off.
            $batch->update(['status' => 'requested', 'approved_by' => null]);

            return $batch->load('lines.product:id,code,name');
        });
    }

    public function transition(ProductionBatch $batch, array $from, string $to, array $extra = []): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $from, $to, $extra) {
            $batch = ProductionBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($batch->status, $from, true), 422, "The batch is {$batch->status}; this action is not allowed.");
            $batch->update(['status' => $to] + $extra);
            Audit::log("production.$to", $batch->batch_no);

            return $batch;
        });
    }

    /** @param array<int,float> $used line id => quantity actually used */
    public function complete(ProductionBatch $batch, float $produced, array $used, float $extra, ?int $extraAccount, string $date, ?int $userId): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $produced, $used, $extra, $extraAccount, $date, $userId) {
            $batch = ProductionBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            abort_unless($batch->status === 'approved', 422, 'Only an approved batch can be completed.');
            abort_unless($produced > 0, 422, 'Produced quantity must be above zero.');
            $lines = $batch->lines()->get();
            $products = $this->stock->lock($lines->pluck('product_id')->push($batch->product_id)->all());

            $total = 0;
            foreach ($lines as $l) {
                $qty = (float) ($used[$l->id] ?? $l->qty);
                abort_if($qty < 0, 422, 'Used quantity cannot be negative.');
                $cost = $qty > 0 ? $this->stock->issueCost($products[$l->product_id], $qty) : 0;
                if ($qty > 0) {
                    $this->stock->move($products[$l->product_id], $batch->warehouse_id, -$qty, -$cost, 'consume', $date, $batch->batch_no);
                    $this->stock->adjust($products[$l->product_id], -$qty, -$cost);
                }
                $l->update(['used_qty' => $qty, 'cost' => $cost]);
                $total += self::cents($cost);
            }
            $extraC = self::cents($extra);
            $voucher = null;
            if ($extraC > 0) {
                abort_unless($extraAccount && Account::where('id', $extraAccount)->where('is_active', true)->whereHas('group', fn ($g) => $g->where('nature', 'expense'))->exists(), 422, 'Choose the expense account the extra cost is taken from.');
                $inv = Account::where('group_id', AccountGroup::where('system_key', 'inventory')->value('id'))->orderBy('id')->firstOrFail();
                // Capitalise the cost: it moves from the expense account into inventory.
                $voucher = $this->acc->post('JV', $date, [['account_id' => $inv->id, 'debit' => $extraC / 100], ['account_id' => $extraAccount, 'credit' => $extraC / 100]], "Production cost {$batch->batch_no}", $batch->batch_no, $userId)->id;
            }
            $totalCost = ($total + $extraC) / 100;
            $fg = $products[$batch->product_id];
            $this->stock->move($fg, $batch->warehouse_id, $produced, $totalCost, 'production', $date, $batch->batch_no);
            $this->stock->adjust($fg, $produced, $totalCost);
            $batch->update(['status' => 'completed', 'produced_qty' => $produced, 'extra_cost' => $extra, 'extra_cost_account_id' => $extraC > 0 ? $extraAccount : null,
                'total_cost' => $totalCost, 'voucher_id' => $voucher, 'completed_by' => $userId]);
            Audit::log('production.complete', $batch->batch_no);

            return $batch->load('lines.product:id,code,name');
        });
    }

    /** Undo a completed batch: needs the finished goods to still be in the warehouse. */
    public function reverse(ProductionBatch $batch, ?int $userId): ProductionBatch
    {
        return DB::transaction(function () use ($batch, $userId) {
            $batch = ProductionBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            abort_unless($batch->status === 'completed', 422, 'Only a completed batch can be reversed.');
            $lines = $batch->lines()->get();
            $products = $this->stock->lock($lines->pluck('product_id')->push($batch->product_id)->all());
            $fg = $products[$batch->product_id];
            $this->stock->move($fg, $batch->warehouse_id, -$batch->produced_qty, -$batch->total_cost, 'void', $batch->date, $batch->batch_no);
            $this->stock->adjust($fg, -$batch->produced_qty, -$batch->total_cost);
            foreach ($lines as $l) {
                if ($l->used_qty > 0) {
                    $this->stock->move($products[$l->product_id], $batch->warehouse_id, $l->used_qty, $l->cost, 'void', $batch->date, $batch->batch_no);
                    $this->stock->adjust($products[$l->product_id], $l->used_qty, $l->cost);
                }
            }
            if ($batch->voucher_id) {
                $this->acc->void(Voucher::findOrFail($batch->voucher_id), (int) $userId);
            }
            $batch->update(['status' => 'reversed']);
            Audit::log('production.reverse', $batch->batch_no);

            return $batch;
        });
    }

    /** Actual cost against the recipe, per material. */
    public function costSheet(ProductionBatch $batch): array
    {
        $batch->load('lines.product:id,code,name', 'product:id,code,name', 'bom.lines');
        $std = [];
        if ($batch->bom && $batch->produced_qty) {
            foreach ($this->scaled($batch->bom, $batch->produced_qty) as $s) {
                $std[$s['product_id']] = $s['qty'];
            }
        }
        $rows = $batch->lines->map(fn ($l) => ['product' => $l->product->name, 'code' => $l->product->code, 'requested' => $l->qty, 'used' => $l->used_qty, 'standard' => $std[$l->product_id] ?? null,
            'variance' => isset($std[$l->product_id]) && $l->used_qty !== null ? round($l->used_qty - $std[$l->product_id], 3) : null, 'cost' => $l->cost]);
        $materials = round($batch->lines->sum('cost'), 2);

        return ['batch_no' => $batch->batch_no, 'product' => $batch->product->name, 'status' => $batch->status, 'produced_qty' => $batch->produced_qty, 'rows' => $rows->values()->all(),
            'materials_cost' => $materials, 'extra_cost' => $batch->extra_cost, 'total_cost' => $batch->total_cost,
            'unit_cost' => $batch->produced_qty ? round($batch->total_cost / $batch->produced_qty, 2) : null];
    }
}
