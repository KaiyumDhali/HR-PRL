<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\StockMove;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public const KINDS = ['category', 'subcategory', 'brand', 'unit', 'type', 'color', 'size', 'fragrance'];

    private function like(string $s): string
    {
        return '%'.addcslashes($s, '%_\\').'%';
    }

    public function attributes(Request $r)
    {
        $q = ProductAttribute::query()->orderBy('name');
        if ($k = $r->query('kind')) {
            abort_unless(in_array($k, self::KINDS, true), 422, 'Unknown kind.');
            $q->where('kind', $k);
        }
        if ($s = $r->query('search')) {
            $q->where('name', 'like', $this->like($s));
        }

        return $q->paginate($this->perPage($r));
    }

    public function saveAttribute(Request $r, ?ProductAttribute $attribute = null)
    {
        $kind = $attribute?->kind ?? $r->input('kind');
        abort_unless(in_array($kind, self::KINDS, true), 422, 'Unknown kind.');
        $data = $r->validate(['name' => ['required', 'string', 'max:120', Rule::unique('product_attributes', 'name')->where('kind', $kind)->ignore($attribute?->id)]]);
        $attribute ? $attribute->update($data) : $attribute = ProductAttribute::create($data + ['kind' => $kind]);

        return response()->json($attribute, $attribute->wasRecentlyCreated ? 201 : 200);
    }

    public function deleteAttribute(ProductAttribute $attribute)
    {
        $attribute->delete(); // products keep working: the foreign keys null out
        Audit::log('attribute.delete', "{$attribute->kind}:{$attribute->name}");

        return response()->noContent();
    }

    public function index(Request $r)
    {
        $q = Product::with('category:id,name', 'brand:id,name', 'unit:id,name')->orderBy('name');
        if ($s = $r->query('search')) {
            $like = $this->like($s);
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('barcode', 'like', $like));
        }
        if ($r->boolean('active')) {
            $q->where('is_active', true);
        }

        return $q->paginate($this->perPage($r));
    }

    public function save(Request $r, ?Product $product = null)
    {
        $attr = fn (string $kind) => ['nullable', Rule::exists('product_attributes', 'id')->where('kind', $kind)];
        $rules = [
            'code' => ['required', 'string', 'max:40', Rule::unique('products', 'code')->ignore($product?->id)],
            'name' => 'required|string|max:200', 'barcode' => 'nullable|string|max:60',
            'purchase_price' => 'nullable|numeric|min:0|max:999999999', 'sale_price' => 'nullable|numeric|min:0|max:999999999',
            'reorder_level' => 'nullable|numeric|min:0|max:999999999', 'is_active' => 'sometimes|boolean',
        ];
        foreach (self::KINDS as $k) {
            $rules["{$k}_id"] = $attr($k);
        }
        $data = $r->validate($rules);
        $data = array_filter($data, fn ($v, $k) => ! in_array($k, ['purchase_price', 'sale_price', 'reorder_level'], true) || $v !== null, ARRAY_FILTER_USE_BOTH);
        $product ? $product->update($data) : $product = Product::create($data);
        Audit::log('product.save', $product->code);

        return response()->json($product, $product->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Product $product)
    {
        abort_if(StockMove::where('product_id', $product->id)->exists() || \App\Models\InvoiceLine::where('product_id', $product->id)->exists(), 422, 'This product has stock history; mark it inactive instead.');
        $product->delete();
        Audit::log('product.delete', $product->code);

        return response()->noContent();
    }

    public function moves(Request $r, Product $product)
    {
        return StockMove::with('warehouse:id,name')->where('product_id', $product->id)->orderByDesc('date')->orderByDesc('id')->paginate($this->perPage($r));
    }
}
