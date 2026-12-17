<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The GA4 property a website's figures are imported from, through a
     * connected Google account.
     */
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->foreignId('google_connection_id')->nullable()->after('install_checked_at')->constrained()->restrictOnDelete();
            $table->string('ga4_property_id', 20)->nullable()->after('google_connection_id');
            $table->string('ga4_property_name', 150)->nullable()->after('ga4_property_id');
            $table->timestamp('ga4_imported_at')->nullable()->after('ga4_property_name');
            $table->string('ga4_last_error', 500)->nullable()->after('ga4_imported_at');
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('google_connection_id');
            $table->dropColumn(['ga4_property_id', 'ga4_property_name', 'ga4_imported_at', 'ga4_last_error']);
        });
    }
};
