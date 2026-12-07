<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMove;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/** Stock ledger. Quantities are per warehouse; value is a moving average kept per product. */
class StockService
{
    public function qty(int $productId, int $warehouseId): float
    {
        return (float) StockMove::where('product_id', $productId)->where('warehouse_id', $warehouseId)->sum('qty');
    }

    /** Serialise concurrent stock changes of the same products (row lock on MySQL/PostgreSQL). */
    public function lock(array $productIds): \Illuminate\Support\Collection
    {
        return Product::whereIn('id', array_unique($productIds))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** Write one stock move. A negative move may never take a warehouse below zero. */
    public function move(Product $p, int $warehouseId, float $qty, float $value, string $type, string $date, ?string $ref): void
    {
        if ($qty < 0 && $this->qty($p->id, $warehouseId) + $qty < -0.0005) {
            abort(422, "Not enough stock of {$p->name} in ".Warehouse::find($warehouseId)?->name.'.');
        }
        StockMove::create(['product_id' => $p->id, 'warehouse_id' => $warehouseId, 'qty' => $qty, 'value' => $value, 'type' => $type, 'ref' => $ref, 'date' => $date]);
    }

    /** Change the product's total quantity and value (not used by transfers). */
    public function adjust(Product $p, float $qty, float $value): void
    {
        $newQty = round($p->stock_qty + $qty, 3);
        abort_if($newQty < -0.0005, 422, "Stock of {$p->name} would go negative.");
        $newValue = abs($newQty) < 0.0005 ? 0 : round($p->stock_value + $value, 2);
        $p->update(['stock_qty' => max($newQty, 0), 'stock_value' => max($newValue, 0)]);
    }

    /** Inventory value of issuing $qty at the current average cost. */
    public function issueCost(Product $p, float $qty): float
    {
        if ($p->stock_qty <= 0 || $qty <= 0) {
            return round($qty * $p->purchase_price, 2);
        }

        return $qty >= $p->stock_qty - 0.0005 ? $p->stock_value : round($qty * $p->stock_value / $p->stock_qty, 2);
    }

    public function report(?int $warehouseId = null): array
    {
        $rows = DB::table('stock_moves as m')->join('products as p', 'p.id', '=', 'm.product_id')->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->when($warehouseId, fn ($q) => $q->where('m.warehouse_id', $warehouseId))
            ->groupBy('m.product_id', 'm.warehouse_id', 'p.code', 'p.name', 'p.stock_qty', 'p.stock_value', 'p.reorder_level', 'w.name')
            ->selectRaw('m.product_id, m.warehouse_id, p.code, p.name, w.name as warehouse, p.reorder_level, p.stock_qty, p.stock_value, SUM(m.qty) as qty')
            ->havingRaw('ABS(SUM(m.qty)) > 0.0005')->orderBy('p.name')->get()
            ->map(function ($r) {
                $avg = $r->stock_qty > 0 ? $r->stock_value / $r->stock_qty : 0;

                return ['product_id' => $r->product_id, 'code' => $r->code, 'name' => $r->name, 'warehouse' => $r->warehouse, 'qty' => round($r->qty, 3),
                    'avg_cost' => round($avg, 2), 'value' => round($r->qty * $avg, 2), 'low' => $r->reorder_level > 0 && $r->stock_qty <= $r->reorder_level];
            });

        return ['rows' => $rows->all(), 'total_value' => round($rows->sum('value'), 2)];
    }
}
