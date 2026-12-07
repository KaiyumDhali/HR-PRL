<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->unique()->constrained()->restrictOnDelete(); // one recipe per finished product
            $t->decimal('quantity', 16, 3); // output the recipe lines are written for
            $t->text('note')->nullable();
            $t->timestamps();
        });
        Schema::create('bom_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 16, 3);
            $t->string('kind', 10)->default('consume'); // consume | wastage (wastage is informational)
        });
        Schema::create('production_batches', function (Blueprint $t) {
            $t->id();
            $t->string('batch_no', 30)->unique();
            $t->string('date', 10)->index();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('bom_id')->nullable()->constrained('boms')->nullOnDelete();
            $t->foreignId('product_order_id')->nullable()->constrained('product_orders')->nullOnDelete();
            $t->decimal('planned_qty', 16, 3);
            $t->decimal('produced_qty', 16, 3)->nullable();
            $t->string('status', 12)->default('requested'); // requested approved completed cancelled reversed
            $t->decimal('extra_cost', 16, 2)->default(0);
            $t->foreignId('extra_cost_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $t->decimal('total_cost', 16, 2)->default(0);
            $t->foreignId('voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $t->text('remarks')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('production_batch_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('production_batch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('qty', 16, 3);          // requested
            $t->decimal('used_qty', 16, 3)->nullable(); // actually consumed
            $t->decimal('cost', 16, 2)->default(0);
        });
        Schema::create('daily_productions', function (Blueprint $t) {
            $t->id();
            $t->string('production_no', 30)->unique();
            $t->string('date', 10)->index();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 16, 3);
            $t->string('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['daily_productions', 'production_batch_lines', 'production_batches', 'bom_lines', 'boms'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
