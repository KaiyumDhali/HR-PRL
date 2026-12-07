<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_attributes', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20); // brand category subcategory color size unit type fragrance
            $t->string('name');
            $t->timestamps();
            $t->unique(['kind', 'name']);
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('address')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name');
            $t->string('barcode', 60)->nullable();
            foreach (['category', 'subcategory', 'brand', 'unit', 'type', 'color', 'size', 'fragrance'] as $k) {
                $t->foreignId("{$k}_id")->nullable()->constrained('product_attributes')->nullOnDelete();
            }
            $t->decimal('purchase_price', 16, 2)->default(0);
            $t->decimal('sale_price', 16, 2)->default(0);
            $t->decimal('reorder_level', 16, 3)->default(0);
            $t->decimal('stock_qty', 16, 3)->default(0);   // all warehouses
            $t->decimal('stock_value', 16, 2)->default(0); // moving-average valuation
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->string('invoice_no', 30)->unique();
            $t->string('type', 16); // sale purchase sale_return purchase_return
            $t->string('date', 10)->index();
            $t->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->foreignId('original_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $t->decimal('subtotal', 16, 2)->default(0);
            $t->decimal('discount', 16, 2)->default(0);
            $t->decimal('vat_rate', 5, 2)->default(0);
            $t->decimal('vat', 16, 2)->default(0);
            $t->decimal('total', 16, 2)->default(0);
            $t->decimal('paid', 16, 2)->default(0); // received / paid / refunded together with the invoice
            $t->string('status', 10)->default('posted');
            $t->text('narration')->nullable();
            $t->foreignId('voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $t->foreignId('payment_voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('invoice_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('original_line_id')->nullable()->constrained('invoice_lines')->restrictOnDelete();
            $t->decimal('qty', 16, 3);
            $t->decimal('rate', 16, 2);
            $t->decimal('gross', 16, 2);
            $t->decimal('net', 16, 2);  // after discount
            $t->decimal('vat', 16, 2)->default(0);
            $t->decimal('cost', 16, 2)->default(0); // inventory value moved
        });
        Schema::create('stock_docs', function (Blueprint $t) {
            $t->id();
            $t->string('doc_no', 30)->unique();
            $t->string('type', 10); // transfer | damage
            $t->string('date', 10);
            $t->foreignId('from_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $t->foreignId('to_warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $t->text('note')->nullable();
            $t->foreignId('voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('stock_doc_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_doc_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('qty', 16, 3);
        });
        Schema::create('stock_moves', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $t->decimal('qty', 16, 3); // signed
            $t->decimal('value', 16, 2)->default(0); // signed
            $t->string('type', 20);
            $t->string('ref', 30)->nullable();
            $t->string('date', 10);
            $t->timestamps();
            $t->index(['product_id', 'warehouse_id']);
        });
    }

    public function down(): void
    {
        foreach (['stock_moves', 'stock_doc_lines', 'stock_docs', 'invoice_lines', 'invoices', 'products', 'warehouses', 'product_attributes'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
