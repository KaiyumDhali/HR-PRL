<?php

namespace App\Models;

class Product extends BaseModel
{
    protected $casts = ['is_active' => 'boolean', 'purchase_price' => 'float', 'sale_price' => 'float', 'reorder_level' => 'float', 'stock_qty' => 'float', 'stock_value' => 'float'];

    public function category()
    {
        return $this->belongsTo(ProductAttribute::class, 'category_id');
    }

    public function subcategory()
    {
        return $this->belongsTo(ProductAttribute::class, 'subcategory_id');
    }

    public function brand()
    {
        return $this->belongsTo(ProductAttribute::class, 'brand_id');
    }

    public function unit()
    {
        return $this->belongsTo(ProductAttribute::class, 'unit_id');
    }

    public function type()
    {
        return $this->belongsTo(ProductAttribute::class, 'type_id');
    }

    public function color()
    {
        return $this->belongsTo(ProductAttribute::class, 'color_id');
    }

    public function size()
    {
        return $this->belongsTo(ProductAttribute::class, 'size_id');
    }

    public function fragrance()
    {
        return $this->belongsTo(ProductAttribute::class, 'fragrance_id');
    }
}
