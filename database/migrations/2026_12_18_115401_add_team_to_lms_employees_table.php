<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The team the LMS lists an employee in (contract L6), recorded when it
     * lists them for a lead, so reports can be narrowed to a team.
     */
    public function up(): void
    {
        Schema::table('lms_employees', function (Blueprint $table) {
            $table->string('team', 100)->nullable()->after('designation');
            $table->index(['organization_id', 'team']);
        });
    }

    public function down(): void
    {
        Schema::table('lms_employees', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'team']);
            $table->dropColumn('team');
        });
    }
};
