<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A run can be for something other than a lead: content approved, a
     * request or invoice past its due date, a review received. Each such
     * subject goes through a workflow once.
     */
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('lead_id')->nullable()->change();
            $table->string('subject_type', 100)->nullable()->after('lead_id');
            $table->unsignedBigInteger('subject_id')->nullable()->after('subject_type');

            $table->unique(['workflow_id', 'subject_type', 'subject_id']);
        });
    }

    /**
     * Runs that were not for a lead cannot exist without these columns, so
     * they are removed first.
     */
    public function down(): void
    {
        DB::table('workflow_runs')->whereNull('lead_id')->delete();

        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->dropUnique(['workflow_id', 'subject_type', 'subject_id']);
            $table->dropColumn(['subject_type', 'subject_id']);
            $table->unsignedBigInteger('lead_id')->nullable(false)->change();
        });
    }
};
