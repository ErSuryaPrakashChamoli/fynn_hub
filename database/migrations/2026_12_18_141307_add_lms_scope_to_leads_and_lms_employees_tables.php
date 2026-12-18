<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whose LMS a lead or an employee belongs to: 0 the organization's
     * (every existing row), otherwise the id of the client (workspace)
     * whose own LMS it is. Two LMSs number their employees alike, so an
     * employee is known by scope and id.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedBigInteger('lms_scope')->default(0)->after('lms_record_id');
        });

        Schema::table('lms_employees', function (Blueprint $table) {
            $table->unsignedBigInteger('lms_scope')->default(0)->after('organization_id');
        });

        Schema::table('lms_employees', function (Blueprint $table) {
            $table->unique(['organization_id', 'lms_scope', 'lms_employee_id']);
            $table->dropUnique(['organization_id', 'lms_employee_id']);
        });
    }

    /**
     * Reverse the migrations. Stops, changing nothing, while a client's own
     * LMS has leads or employees here: they would pass for the
     * organization's.
     */
    public function down(): void
    {
        if (DB::table('leads')->where('lms_scope', '>', 0)->exists() || DB::table('lms_employees')->where('lms_scope', '>', 0)->exists()) {
            throw new RuntimeException('Leads or employees of a client\'s own LMS would be taken for the organization\'s.');
        }

        Schema::table('lms_employees', function (Blueprint $table) {
            $table->unique(['organization_id', 'lms_employee_id']);
            $table->dropUnique(['organization_id', 'lms_scope', 'lms_employee_id']);
        });

        Schema::table('lms_employees', function (Blueprint $table) {
            $table->dropColumn('lms_scope');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('lms_scope');
        });
    }
};
