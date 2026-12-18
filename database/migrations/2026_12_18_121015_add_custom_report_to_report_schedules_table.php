<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The custom report a schedule sends, when it sends one. A custom
     * report cannot be deleted while a schedule sends it.
     */
    public function up(): void
    {
        Schema::table('report_schedules', function (Blueprint $table) {
            $table->foreignId('custom_report_id')->nullable()->after('report')->constrained()->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('report_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('custom_report_id');
        });
    }
};
