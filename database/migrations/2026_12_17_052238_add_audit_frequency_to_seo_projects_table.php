<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How often the site is audited without being asked: manual, weekly or
     * monthly.
     */
    public function up(): void
    {
        Schema::table('seo_projects', function (Blueprint $table) {
            $table->string('audit_frequency', 10)->default('manual')->after('start_url');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('seo_projects', function (Blueprint $table) {
            $table->dropColumn('audit_frequency');
        });
    }
};
