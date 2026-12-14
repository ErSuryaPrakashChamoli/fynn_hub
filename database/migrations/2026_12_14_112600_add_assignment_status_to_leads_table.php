<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a lead stands in assignment, separate from its delivery to the
     * LMS: left to the LMS, requested, pooled, claimed or confirmed.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('assignment_status', 30)->nullable()->after('distribution_reason');
            $table->index(['organization_id', 'assignment_status']);
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'assignment_status']);
            $table->dropColumn('assignment_status');
        });
    }
};
