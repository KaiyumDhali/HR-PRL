<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_orders', function (Blueprint $t) {
            $t->id();
            $t->string('order_no', 30)->unique();
            $t->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $t->string('order_date', 10)->index();
            $t->string('delivery_date', 10)->nullable();
            $t->string('status', 12)->default('pending'); // pending approved invoiced cancelled
            $t->text('remarks')->nullable();
            $t->foreignId('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('sales_order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sales_order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('qty', 16, 3);
            $t->decimal('rate', 16, 2);
            $t->decimal('discount', 16, 2)->default(0);
        });
        Schema::create('service_contracts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $t->string('service_type', 10); // free | paid
            $t->string('start_date', 10);
            $t->string('end_date', 10);
            $t->unsignedInteger('quantity')->default(1);
            $t->text('location')->nullable();
            $t->text('description')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('service_visits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_contract_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('number');
            $t->string('due_date', 10)->index();
            $t->string('actual_date', 10)->nullable();
            $t->string('technician', 100)->nullable();
            $t->string('technician_mobile', 20)->nullable();
            $t->text('remarks')->nullable();
            $t->string('status', 10)->default('pending'); // pending | done
            $t->foreignId('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['service_contract_id', 'number']);
        });
        Schema::create('product_orders', function (Blueprint $t) {
            $t->id();
            $t->string('order_number', 40)->unique();
            $t->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $t->string('order_category', 60)->nullable();
            $t->string('order_type', 60)->nullable();
            $t->string('manufacturer_article_no', 60)->nullable();
            $t->string('customer_article_no', 60)->nullable();
            $t->string('last_no', 60)->nullable();
            $t->string('order_date', 10);
            $t->string('delivery_date', 10)->nullable();
            $t->text('description')->nullable();
            $t->text('remarks')->nullable();
            $t->string('status', 14)->default('draft'); // draft confirmed in_production completed cancelled
            $t->decimal('total_qty', 16, 3)->default(0);
            $t->decimal('total_amount', 16, 2)->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('product_order_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_order_id')->constrained()->cascadeOnDelete();
            $t->string('colors')->nullable();
            $t->string('image')->nullable();
        });
        Schema::create('product_order_sizes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_order_item_id')->constrained()->cascadeOnDelete();
            $t->foreignId('size_id')->nullable()->constrained('product_attributes')->nullOnDelete();
            $t->decimal('quantity', 16, 3);
            $t->decimal('unit_price', 16, 2);
            $t->decimal('total_price', 16, 2);
        });
    }

    public function down(): void
    {
        foreach (['product_order_sizes', 'product_order_items', 'product_orders', 'service_visits', 'service_contracts', 'sales_order_lines', 'sales_orders'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
