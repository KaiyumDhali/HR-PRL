<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $t) {
            $t->string('name')->primary();
            $t->unsignedBigInteger('value')->default(0);
        });
        Schema::create('account_groups', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name');
            $t->foreignId('parent_id')->nullable()->constrained('account_groups')->restrictOnDelete();
            $t->string('nature', 10); // asset | liability | equity | income | expense
            $t->string('system_key', 20)->nullable()->unique(); // receivable | payable | cash | bank
            $t->timestamps();
        });
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('group_id')->constrained('account_groups')->restrictOnDelete();
            $t->string('name')->unique();
            $t->string('mobile', 40)->nullable();
            $t->string('email')->nullable();
            $t->string('address')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('vouchers', function (Blueprint $t) {
            $t->id();
            $t->string('voucher_no', 30)->unique();
            $t->string('type', 4); // CR receipt, CP payment, JV journal
            $t->string('date', 10)->index();
            $t->text('narration')->nullable();
            $t->string('reference', 80)->nullable();
            $t->string('status', 10)->default('posted'); // posted | void
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('voucher_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->decimal('debit', 16, 2)->default(0);
            $t->decimal('credit', 16, 2)->default(0);
            $t->string('memo')->nullable();
            $t->index(['account_id', 'voucher_id']);
        });
        Schema::create('customer_types', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });
        Schema::create('parties', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 10); // customer | supplier
            $t->foreignId('account_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('customer_type_id')->nullable()->constrained()->nullOnDelete();
            $t->string('code', 40)->nullable();
            $t->string('name');
            $t->string('contact_person')->nullable();
            $t->string('mobile', 40)->nullable();
            $t->string('email')->nullable();
            $t->text('address')->nullable();
            $t->text('shipping_address')->nullable();
            $t->string('nid', 40)->nullable();
            $t->string('vat_reg_no', 60)->nullable();
            $t->string('tin_no', 60)->nullable();
            $t->string('trade_license', 60)->nullable();
            $t->decimal('discount_rate', 5, 2)->default(0);
            $t->decimal('credit_limit', 16, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['kind', 'code']);
        });
    }

    public function down(): void
    {
        foreach (['parties', 'customer_types', 'voucher_lines', 'vouchers', 'accounts', 'account_groups', 'sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
