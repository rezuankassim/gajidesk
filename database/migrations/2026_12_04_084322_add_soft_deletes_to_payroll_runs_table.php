<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $usesSqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table('payroll_runs', function (Blueprint $table) use ($usesSqlite): void {
            $table->softDeletes();

            // Deleted runs have a null slot, leaving their month available for a replacement.
            $activeSlot = $table->smallInteger('active_slot')->nullable();
            $expression = 'case when deleted_at is null then 1 end';

            if ($usesSqlite) {
                $activeSlot->virtualAs($expression);
            } else {
                $activeSlot->storedAs($expression);
            }

            $table->unique(['payroll_employer_id', 'period', 'active_slot'], 'payroll_runs_active_period_unique');
            $table->dropUnique(['payroll_employer_id', 'period']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('payroll_runs')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('This migration cannot be reversed while deleted payroll runs are retained.');
        }

        Schema::table('payroll_runs', function (Blueprint $table): void {
            $table->unique(['payroll_employer_id', 'period']);
            $table->dropUnique('payroll_runs_active_period_unique');
            $table->dropColumn('active_slot');
            $table->dropSoftDeletes();
        });
    }
};
