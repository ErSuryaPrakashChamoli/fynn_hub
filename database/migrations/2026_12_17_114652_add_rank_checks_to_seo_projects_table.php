<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where and in which language a project's keywords are looked up on
     * Google by the rank-check provider each day; none until a member
     * turns the checks on. The reason the last checks failed is kept.
     */
    public function up(): void
    {
        Schema::table('seo_projects', function (Blueprint $table) {
            $table->string('rank_location', 150)->nullable()->after('search_console_last_error');
            $table->string('rank_language', 10)->nullable()->after('rank_location');
            $table->string('rank_last_error', 500)->nullable()->after('rank_language');
        });
    }

    public function down(): void
    {
        Schema::table('seo_projects', function (Blueprint $table) {
            $table->dropColumn(['rank_location', 'rank_language', 'rank_last_error']);
        });
    }
};
