<?php

namespace App\Http\Controllers;

use App\Models\Party;
use App\Models\ProductOrder;
use App\Models\ProductOrderItem;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Customer production orders: article, colours and a size/quantity/price grid. Totals are computed here. */
class ProductOrderController extends Controller
{
    private const FLOW = ['draft' => ['confirmed', 'cancelled'], 'confirmed' => ['in_production', 'cancelled'], 'in_production' => ['completed', 'cancelled'], 'completed' => [], 'cancelled' => []];

    private function rules(?ProductOrder $o = null): array
    {
        return [
            'party_id' => 'required|exists:parties,id', 'order_number' => ['required', 'string', 'max:40', Rule::unique('product_orders', 'order_number')->ignore($o?->id)],
            'order_category' => 'nullable|string|max:60', 'order_type' => 'nullable|string|max:60', 'manufacturer_article_no' => 'nullable|string|max:60',
            'customer_article_no' => 'nullable|string|max:60', 'last_no' => 'nullable|string|max:60', 'order_date' => 'required|date_format:Y-m-d',
            'delivery_date' => 'nullable|date_format:Y-m-d|after_or_equal:order_date', 'description' => 'nullable|string', 'remarks' => 'nullable|string',
            'items' => 'required|array|min:1|max:100', 'items.*.colors' => 'nullable|array|max:30', 'items.*.colors.*' => 'string|max:40',
            'items.*.sizes' => 'required|array|min:1|max:60', 'items.*.sizes.*.size_id' => ['nullable', Rule::exists('product_attributes', 'id')->where('kind', 'size')],
            'items.*.sizes.*.quantity' => 'required|numeric|gt:0|max:999999999', 'items.*.sizes.*.unit_price' => 'required|numeric|min:0|max:999999999',
        ];
    }

    private function fill(ProductOrder $o, array $d): void
    {
        // Keep existing images when an item id is sent back, drop images of removed items.
        $keep = collect($d['items'])->pluck('id')->filter()->all();
        foreach ($o->items()->whereNotIn('id', $keep)->get() as $old) {
            $old->image && Storage::disk('local')->delete($old->image);
            $old->delete();
        }
        $qty = $amount = 0;
        foreach ($d['items'] as $it) {
            $item = ! empty($it['id']) ? $o->items()->findOrFail($it['id']) : $o->items()->create([]);
            $item->update(['colors' => implode(', ', array_unique($it['colors'] ?? []))]);
            $item->sizes()->delete();
            foreach ($it['sizes'] as $s) {
                $total = round($s['quantity'] * $s['unit_price'], 2);
                $item->sizes()->create(['size_id' => $s['size_id'] ?? null, 'quantity' => $s['quantity'], 'unit_price' => $s['unit_price'], 'total_price' => $total]);
                $qty += $s['quantity'];
                $amount += $total;
            }
        }
        $o->update(['total_qty' => $qty, 'total_amount' => round($amount, 2)]);
    }

    public function index(Request $r)
    {
        $q = ProductOrder::with('party:id,name')->orderByDesc('order_date')->orderByDesc('id');
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($s = $r->query('search')) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('order_number', 'like', $like)->orWhere('customer_article_no', 'like', $like)->orWhere('manufacturer_article_no', 'like', $like));
        }

        return $q->paginate($this->perPage($r));
    }

    public function show(ProductOrder $order)
    {
        return $order->load('party:id,name', 'items.sizes.size:id,name');
    }

    public function store(Request $r)
    {
        $d = $r->validate($this->rules());
        abort_unless(Party::where('id', $d['party_id'])->where('kind', 'customer')->exists(), 422, 'Choose a customer.');

        return response()->json(DB::transaction(function () use ($d, $r) {
            $o = ProductOrder::create(collect($d)->except('items')->all() + ['created_by' => $r->user()->id]);
            $this->fill($o, $d);
            Audit::log('product_order.create', $o->order_number);

            return $o->load('items.sizes');
        }), 201);
    }

    public function update(Request $r, ProductOrder $order)
    {
        $d = $r->validate($this->rules($order) + ['items.*.id' => 'nullable|integer']);

        return DB::transaction(function () use ($d, $order) {
            $order = ProductOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === 'draft', 422, 'Only a draft order can be edited.');
            abort_unless(Party::where('id', $d['party_id'])->where('kind', 'customer')->exists(), 422, 'Choose a customer.');
            $order->update(collect($d)->except('items')->all());
            $this->fill($order, $d);

            return $order->load('items.sizes');
        });
    }

    public function status(Request $r, ProductOrder $order)
    {
        $to = $r->validate(['status' => 'required|in:confirmed,in_production,completed,cancelled'])['status'];

        return DB::transaction(function () use ($order, $to) {
            $order = ProductOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($to, self::FLOW[$order->status], true), 422, "Cannot move an order from {$order->status} to $to.");
            $order->update(['status' => $to]);
            Audit::log("product_order.$to", $order->order_number);

            return $order;
        });
    }

    public function destroy(ProductOrder $order)
    {
        abort_unless($order->status === 'draft', 422, 'Only a draft order can be deleted; cancel it instead.');
        foreach ($order->items as $i) {
            $i->image && Storage::disk('local')->delete($i->image);
        }
        $order->delete();

        return response()->noContent();
    }

    public function uploadImage(Request $r, ProductOrderItem $item)
    {
        $r->validate(['image' => 'required|image|mimes:jpg,jpeg,png|max:3072']);
        abort_unless($item->order->status === 'draft', 422, 'Images can only be changed on a draft order.');
        $item->image && Storage::disk('local')->delete($item->image);
        $item->update(['image' => $r->file('image')->store('product-orders', 'local')]);

        return $item;
    }

    public function image(ProductOrderItem $item)
    {
        abort_unless($item->image && Storage::disk('local')->exists($item->image), 404);

        return Storage::disk('local')->response($item->image);
    }
}
