<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payroll_employers', function (Blueprint $table): void {
            // Legacy employers have no recorded team owner and stay unassigned.
            $table->foreignId('team_id')->nullable()->unique()->constrained();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payroll_employers', function (Blueprint $table): void {
            $table->dropForeign(['team_id']);
            $table->dropUnique(['team_id']);
            $table->dropColumn('team_id');
        });
    }
};
