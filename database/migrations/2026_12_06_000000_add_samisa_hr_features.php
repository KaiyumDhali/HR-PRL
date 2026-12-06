<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $masters = ['branches', 'sections', 'lines', 'grades', 'employee_types', 'salary_sections'];

    public function up(): void
    {
        foreach ($this->masters as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->unique();
                $t->string('code', 20)->nullable();
                $t->timestamps();
            });
        }

        Schema::table('employees', function (Blueprint $t) {
            foreach (['branch_id' => 'branches', 'section_id' => 'sections', 'line_id' => 'lines', 'grade_id' => 'grades',
                'employee_type_id' => 'employee_types', 'salary_section_id' => 'salary_sections'] as $col => $table) {
                $t->foreignId($col)->nullable()->constrained($table)->nullOnDelete();
            }
            foreach (['father_name', 'mother_name', 'blood_group', 'marital_status', 'spouse_name', 'religion',
                'emergency_contact_name', 'emergency_contact_phone', 'highest_education', 'quit_type'] as $col) {
                $t->string($col)->nullable();
            }
            $t->text('permanent_address')->nullable();
            $t->boolean('salary_held_up')->default(false);
            $t->boolean('overtime_enabled')->default(false);
        });

        Schema::table('shifts', fn (Blueprint $t) => $t->unsignedInteger('break_minutes')->default(0));
        Schema::table('holidays', fn (Blueprint $t) => $t->string('end_date', 10)->nullable());
        Schema::table('attendances', function (Blueprint $t) {
            $t->unsignedInteger('left_early_minutes')->default(0);
            $t->boolean('late_excused')->default(false);
            $t->boolean('early_excused')->default(false);
        });
        Schema::table('leave_requests', function (Blueprint $t) {
            $t->unsignedTinyInteger('stage')->default(0);
            $t->json('approvals')->nullable();
        });
        Schema::table('payslips', function (Blueprint $t) {
            foreach (['head_income', 'head_deduction', 'late_deduction'] as $col) {
                $t->decimal($col, 12, 2)->default(0);
            }
        });

        Schema::create('employee_educations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('degree');
            $t->string('institution');
            $t->string('passing_year', 4)->nullable();
            $t->string('result', 40)->nullable();
            $t->timestamps();
        });
        Schema::create('employee_job_histories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('company');
            $t->string('position');
            $t->string('from_date', 10)->nullable();
            $t->string('to_date', 10)->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('employee_job_responsibilities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->timestamps();
        });
        Schema::create('promotions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('designation_id')->nullable()->constrained()->nullOnDelete();
            $t->string('effective_date', 10);
            $t->string('description')->nullable();
            $t->boolean('applied')->default(false);
            $t->timestamps();
        });
        Schema::create('resignations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('notice_date', 10)->nullable();
            $t->string('resignation_date', 10);
            $t->string('last_working_date', 10);
            $t->string('description')->nullable();
            $t->timestamps();
        });
        Schema::create('terminations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('notice_date', 10)->nullable();
            $t->string('termination_date', 10);
            $t->string('description')->nullable();
            $t->timestamps();
        });
        Schema::create('meetings', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('date', 10);
            $t->string('time', 5)->nullable();
            $t->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $t->json('department_ids')->nullable();
            $t->json('employee_ids')->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
        });
        Schema::create('attendance_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('date', 10);
            $t->string('type', 20); // delay_in, early_out, out_of_office
            $t->string('expected_time', 5)->nullable();
            $t->string('remarks')->nullable();
            $t->string('status', 20)->default('pending');
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('leave_entitlements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('year');
            $t->decimal('days', 5, 1);
            $t->timestamps();
            $t->unique(['employee_id', 'leave_type_id', 'year']);
        });
        Schema::create('late_leave_deductions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('month', 7)->index();
            $t->string('kind', 10); // leave | salary
            $t->foreignId('leave_type_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedInteger('days');
            $t->unsignedInteger('late_count')->default(0);
            $t->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('overtime_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('month', 7)->index();
            $t->string('date', 10)->nullable();
            $t->unsignedInteger('minutes');
            $t->string('source', 10)->default('auto'); // auto | manual
            $t->string('status', 10)->default('draft'); // draft | approved | rejected
            $t->string('note')->nullable();
            $t->timestamps();
        });
        Schema::create('pay_heads', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('type', 10); // income | deduction
            $t->string('formula', 200);
            $t->boolean('requires_full_attendance')->default(false);
            $t->boolean('is_active')->default(true);
            $t->string('remarks')->nullable();
            $t->timestamps();
        });
        Schema::create('employee_pay_heads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->foreignId('pay_head_id')->constrained()->cascadeOnDelete();
            $t->string('effective_date', 10);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['employee_pay_heads', 'pay_heads', 'overtime_entries', 'late_leave_deductions', 'leave_entitlements', 'attendance_requests',
            'meetings', 'terminations', 'resignations', 'promotions', 'employee_job_responsibilities', 'employee_job_histories', 'employee_educations'] as $t) {
            Schema::dropIfExists($t);
        }
        // Column removals on existing tables are omitted: the whole schema is rebuilt with migrate:fresh.
        foreach (array_reverse($this->masters) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
