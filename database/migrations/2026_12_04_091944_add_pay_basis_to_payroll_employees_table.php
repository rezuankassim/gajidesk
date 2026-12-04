<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_employees', function (Blueprint $table): void {
            $table->string('pay_basis')->default('monthly');
        });
    }

    public function down(): void
    {
        if (DB::table('payroll_employees')->where('pay_basis', '!=', 'monthly')->exists()
            || DB::table('payroll_rows')->whereIn('inputs->pay_basis', ['daily', 'hourly'])->exists()) {
            throw new RuntimeException('This migration cannot be reversed while daily or hourly payroll exists.');
        }

        Schema::table('payroll_employees', function (Blueprint $table): void {
            $table->dropColumn('pay_basis');
        });
    }
};
