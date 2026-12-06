<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 20)->default('employee');
            $t->boolean('is_active')->default(true);
        });
        Schema::create('api_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('token', 64)->unique();
            $t->dateTime('expires_at');
            $t->timestamps();
        });
        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('code', 20)->nullable();
            $t->text('description')->nullable();
            $t->timestamps();
        });
        Schema::create('designations', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $t->string('grade', 30)->nullable();
            $t->timestamps();
        });
        Schema::create('shifts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('start_time', 5);
            $t->string('end_time', 5);
            $t->unsignedInteger('grace_minutes')->default(15);
            $t->timestamps();
        });
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('phone', 30)->nullable();
            $t->string('gender', 10)->nullable();
            $t->string('date_of_birth', 10)->nullable();
            $t->string('join_date', 10);
            $t->string('exit_date', 10)->nullable();
            $t->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('designation_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('shift_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->string('status', 20)->default('active');
            $t->string('employment_type', 20)->default('permanent');
            $t->string('nid', 40)->nullable();
            $t->text('address')->nullable();
            $t->string('bank_name')->nullable();
            $t->string('bank_account', 50)->nullable();
            foreach (['basic_salary', 'house_rent', 'medical_allowance', 'transport_allowance', 'other_allowance'] as $col) {
                $t->decimal($col, 12, 2)->default(0);
            }
            $t->decimal('pf_percent', 5, 2)->default(0);
            $t->boolean('tax_enabled')->default(true);
            $t->timestamps();
        });
        Schema::create('attendances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('date', 10)->index();
            $t->string('check_in', 5)->nullable();
            $t->string('check_out', 5)->nullable();
            $t->string('status', 20)->default('present');
            $t->unsignedInteger('late_minutes')->default(0);
            $t->unsignedInteger('work_minutes')->default(0);
            $t->unsignedInteger('overtime_minutes')->default(0);
            $t->string('note')->nullable();
            $t->timestamps();
            $t->unique(['employee_id', 'date']);
        });
        Schema::create('holidays', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('date', 10)->unique();
            $t->string('type', 30)->default('public');
            $t->timestamps();
        });
        Schema::create('leave_types', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->unsignedInteger('days_per_year');
            $t->boolean('is_paid')->default(true);
            $t->timestamps();
        });
        Schema::create('leave_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->foreignId('leave_type_id')->constrained()->restrictOnDelete();
            $t->string('from_date', 10);
            $t->string('to_date', 10);
            $t->unsignedInteger('days');
            $t->text('reason')->nullable();
            $t->string('status', 20)->default('pending');
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('decision_note')->nullable();
            $t->timestamps();
        });
        Schema::create('salary_adjustments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('type', 20);
            $t->string('title');
            $t->decimal('amount', 12, 2);
            $t->string('month', 7)->index();
            $t->timestamps();
        });
        Schema::create('loans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->decimal('amount', 12, 2);
            $t->decimal('installment', 12, 2);
            $t->decimal('paid', 12, 2)->default(0);
            $t->string('reason')->nullable();
            $t->string('status', 20)->default('pending');
            $t->timestamps();
        });
        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->string('month', 7)->unique();
            $t->string('status', 20)->default('draft');
            $t->decimal('total_gross', 14, 2)->default(0);
            $t->decimal('total_deductions', 14, 2)->default(0);
            $t->decimal('total_net', 14, 2)->default(0);
            $t->unsignedInteger('employee_count')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('paid_at')->nullable();
            $t->timestamps();
        });
        Schema::create('payslips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            foreach (['basic', 'allowances', 'overtime', 'bonus', 'reimbursement', 'gross', 'absence_deduction', 'tax',
                'provident_fund', 'employer_pf', 'loan_deduction', 'other_deduction', 'total_deductions', 'net'] as $col) {
                $t->decimal($col, 12, 2)->default(0);
            }
            $t->unsignedInteger('working_days')->default(0);
            $t->decimal('unpaid_days', 5, 1)->default(0);
            $t->json('breakdown')->nullable();
            $t->timestamps();
            $t->unique(['payroll_run_id', 'employee_id']);
        });
        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->string('category', 40);
            $t->decimal('amount', 12, 2);
            $t->string('date', 10);
            $t->string('status', 20)->default('pending');
            $t->foreignId('payslip_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('job_openings', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedInteger('vacancies')->default(1);
            $t->text('description')->nullable();
            $t->string('status', 20)->default('open');
            $t->string('deadline', 10)->nullable();
            $t->timestamps();
        });
        Schema::create('candidates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('job_opening_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('email');
            $t->string('phone', 30)->nullable();
            $t->string('stage', 20)->default('applied');
            $t->unsignedTinyInteger('rating')->nullable();
            $t->text('cv_text')->nullable();
            $t->text('notes')->nullable();
            $t->text('ai_summary')->nullable();
            $t->timestamps();
        });
        Schema::create('performance_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('period', 30);
            $t->unsignedTinyInteger('rating');
            $t->text('strengths')->nullable();
            $t->text('improvements')->nullable();
            $t->text('goals')->nullable();
            $t->timestamps();
        });
        Schema::create('assets', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('tag', 40)->unique();
            $t->string('category', 40)->nullable();
            $t->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 20)->default('available');
            $t->string('assigned_date', 10)->nullable();
            $t->timestamps();
        });
        Schema::create('announcements', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->text('body');
            $t->timestamps();
        });
        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->string('path');
            $t->string('original_name');
            $t->timestamps();
        });
        Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->text('value');
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 60);
            $t->string('subject')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'settings', 'documents', 'announcements', 'assets', 'performance_reviews', 'candidates', 'job_openings',
            'expenses', 'payslips', 'payroll_runs', 'loans', 'salary_adjustments', 'leave_requests', 'leave_types', 'holidays',
            'attendances', 'employees', 'shifts', 'designations', 'departments', 'api_tokens'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role', 'is_active']));
    }
};
