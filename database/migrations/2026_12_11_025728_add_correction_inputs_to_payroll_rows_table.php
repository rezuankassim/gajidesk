<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_rows', function (Blueprint $table): void {
            $table->json('correction_inputs')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_rows', function (Blueprint $table): void {
            $table->dropColumn('correction_inputs');
        });
    }
};
