<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('base_salary_kobo')->default(0)->after('employment_type');
            $table->unsignedBigInteger('housing_allowance_kobo')->default(0)->after('base_salary_kobo');
            $table->unsignedBigInteger('transport_allowance_kobo')->default(0)->after('housing_allowance_kobo');
            $table->unsignedBigInteger('other_allowance_kobo')->default(0)->after('transport_allowance_kobo');
            $table->string('bank_name', 120)->nullable()->after('other_allowance_kobo');
            $table->string('bank_account_number', 32)->nullable()->after('bank_name');
            $table->string('bank_account_name', 120)->nullable()->after('bank_account_number');
            $table->string('tax_id', 64)->nullable()->after('bank_account_name');
            $table->string('pension_pin', 64)->nullable()->after('tax_id');
            $table->boolean('paye_enabled')->default(true)->after('pension_pin');
            $table->boolean('pension_enabled')->default(true)->after('paye_enabled');
            $table->boolean('nhf_enabled')->default(false)->after('pension_enabled');
        });

        Schema::create('payroll_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('run_number', 40)->unique();
            $table->date('period_start');
            $table->date('period_end');
            $table->date('pay_date');
            $table->string('status', 24)->default('draft'); // draft | approved | paid | cancelled
            $table->unsignedBigInteger('total_gross_kobo')->default(0);
            $table->unsignedBigInteger('total_deductions_kobo')->default(0);
            $table->unsignedBigInteger('total_paye_kobo')->default(0);
            $table->unsignedBigInteger('total_pension_employee_kobo')->default(0);
            $table->unsignedBigInteger('total_pension_employer_kobo')->default(0);
            $table->unsignedBigInteger('total_net_kobo')->default(0);
            $table->unsignedBigInteger('expense_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'pay_date'], 'tenant_payroll_status_idx');
        });

        Schema::create('payroll_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('employee_name', 160);
            $table->string('employee_code', 40)->nullable();
            $table->string('job_title', 120)->nullable();
            $table->unsignedBigInteger('base_salary_kobo')->default(0);
            $table->unsignedBigInteger('allowances_kobo')->default(0);
            $table->unsignedBigInteger('bonus_kobo')->default(0);
            $table->unsignedBigInteger('gross_pay_kobo')->default(0);
            $table->unsignedBigInteger('paye_tax_kobo')->default(0);
            $table->unsignedBigInteger('pension_employee_kobo')->default(0);
            $table->unsignedBigInteger('pension_employer_kobo')->default(0);
            $table->unsignedBigInteger('nhf_kobo')->default(0);
            $table->unsignedBigInteger('other_deductions_kobo')->default(0);
            $table->unsignedBigInteger('total_deductions_kobo')->default(0);
            $table->unsignedBigInteger('net_pay_kobo')->default(0);
            $table->string('bank_name', 120)->nullable();
            $table->string('bank_account_number', 32)->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_items');
        Schema::dropIfExists('payroll_runs');
        Schema::table('employee_profiles', function (Blueprint $table): void {
            $table->dropColumn([
                'base_salary_kobo',
                'housing_allowance_kobo',
                'transport_allowance_kobo',
                'other_allowance_kobo',
                'bank_name',
                'bank_account_number',
                'bank_account_name',
                'tax_id',
                'pension_pin',
                'paye_enabled',
                'pension_enabled',
                'nhf_enabled',
            ]);
        });
    }
};
