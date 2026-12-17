<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Search Console property an SEO project's search figures are
     * imported from, through a connected Google account.
     */
    public function up(): void
    {
        Schema::table('seo_projects', function (Blueprint $table) {
            $table->foreignId('google_connection_id')->nullable()->after('audit_frequency')->constrained()->restrictOnDelete();
            $table->string('search_console_site', 300)->nullable()->after('google_connection_id');
            $table->timestamp('search_console_imported_at')->nullable()->after('search_console_site');
            $table->string('search_console_last_error', 500)->nullable()->after('search_console_imported_at');
        });
    }

    public function down(): void
    {
        Schema::table('seo_projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('google_connection_id');
            $table->dropColumn(['search_console_site', 'search_console_imported_at', 'search_console_last_error']);
        });
    }
};
