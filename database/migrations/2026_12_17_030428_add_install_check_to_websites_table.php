<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The last check of whether the website carries the FLI snippet: when,
     * which page, what was found and why.
     */
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->string('install_status', 20)->nullable()->after('last_event_at');
            $table->string('install_detail', 300)->nullable()->after('install_status');
            $table->string('install_checked_url', 500)->nullable()->after('install_detail');
            $table->timestamp('install_checked_at')->nullable()->after('install_checked_url');
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn(['install_status', 'install_detail', 'install_checked_url', 'install_checked_at']);
        });
    }
};
