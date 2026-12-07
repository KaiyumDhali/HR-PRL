<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lift_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $t->string('lift_code', 50)->nullable()->unique();
            $t->string('site_name', 150);
            $t->text('site_address')->nullable();
            $t->string('brand', 100)->nullable();
            $t->string('model', 100)->nullable();
            $t->unsignedInteger('capacity_persons')->nullable();
            $t->unsignedInteger('floors')->nullable();
            $t->string('installation_date', 10)->nullable();
            $t->boolean('is_active')->default(true);
            $t->text('remarks')->nullable();
            $t->timestamps();
        });
        Schema::create('lift_contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_no', 30)->unique();
            $t->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $t->string('start_date', 10);
            $t->string('end_date', 10)->index();
            $t->string('billing_cycle', 12); // monthly quarterly half_yearly yearly
            $t->decimal('fee_per_cycle', 16, 2);
            $t->unsignedInteger('visits_per_year')->default(0);
            $t->string('next_bill_date', 10)->nullable();
            $t->string('status', 10)->default('active'); // active | cancelled
            $t->text('terms')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('lift_contract_unit', function (Blueprint $t) {
            $t->foreignId('lift_contract_id')->constrained()->cascadeOnDelete();
            $t->foreignId('lift_unit_id')->constrained()->restrictOnDelete();
            $t->primary(['lift_contract_id', 'lift_unit_id']);
        });
        Schema::create('lift_bills', function (Blueprint $t) {
            $t->id();
            $t->string('bill_no', 30)->unique();
            $t->string('bill_date', 10)->index();
            $t->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $t->string('bill_type', 4); // amc | job
            $t->foreignId('contract_id')->nullable()->constrained('lift_contracts')->restrictOnDelete();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('period_from', 10)->nullable();
            $t->string('period_to', 10)->nullable();
            $t->decimal('service_amount', 16, 2)->default(0);
            $t->decimal('parts_amount', 16, 2)->default(0);
            $t->decimal('discount', 16, 2)->default(0);
            $t->decimal('total_amount', 16, 2);
            $t->decimal('paid_amount', 16, 2)->default(0);
            $t->string('status', 10)->default('unpaid'); // unpaid partial paid cancelled
            $t->text('remarks')->nullable();
            $t->foreignId('voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('lift_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('job_no', 30)->unique();
            $t->foreignId('lift_unit_id')->constrained()->restrictOnDelete();
            $t->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $t->foreignId('contract_id')->nullable()->constrained('lift_contracts')->nullOnDelete();
            $t->string('job_type', 12); // amc_visit repair breakdown
            $t->string('scheduled_date', 10)->index();
            $t->string('completed_date', 10)->nullable();
            $t->string('technician_name', 100)->nullable();
            $t->string('technician_mobile', 20)->nullable();
            $t->text('problem')->nullable();
            $t->text('work_done')->nullable();
            $t->string('status', 10)->default('scheduled'); // scheduled completed cancelled
            $t->boolean('is_billable')->default(false);
            $t->decimal('service_charge', 16, 2)->default(0);
            $t->decimal('parts_total', 16, 2)->default(0);
            $t->foreignId('bill_id')->nullable()->constrained('lift_bills')->nullOnDelete();
            $t->foreignId('parts_voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('lift_job_parts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lift_job_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 16, 3);
            $t->decimal('unit_price', 16, 2)->default(0);
            $t->decimal('cost', 16, 2)->default(0);
            $t->decimal('total_amount', 16, 2)->default(0);
        });
        Schema::create('lift_bill_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lift_bill_id')->constrained()->restrictOnDelete();
            $t->string('payment_date', 10);
            $t->decimal('amount', 16, 2);
            $t->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $t->string('remarks')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['lift_bill_payments', 'lift_job_parts', 'lift_jobs', 'lift_bills', 'lift_contract_unit', 'lift_contracts', 'lift_units'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
