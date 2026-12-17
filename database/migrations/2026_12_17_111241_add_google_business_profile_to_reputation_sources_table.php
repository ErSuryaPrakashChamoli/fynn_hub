<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Google Business Profile location a Google review source's
     * reviews are read from, through a connected Google account
     * ("accounts/{account}/locations/{location}").
     */
    public function up(): void
    {
        Schema::table('reputation_sources', function (Blueprint $table) {
            $table->foreignId('google_connection_id')->nullable()->after('is_active')->constrained()->restrictOnDelete();
            $table->string('gbp_location', 100)->nullable()->after('google_connection_id');
            $table->string('gbp_location_title', 150)->nullable()->after('gbp_location');
            $table->timestamp('gbp_imported_at')->nullable()->after('gbp_location_title');
            $table->string('gbp_last_error', 500)->nullable()->after('gbp_imported_at');
        });
    }

    public function down(): void
    {
        Schema::table('reputation_sources', function (Blueprint $table) {
            $table->dropConstrainedForeignId('google_connection_id');
            $table->dropColumn(['gbp_location', 'gbp_location_title', 'gbp_imported_at', 'gbp_last_error']);
        });
    }
};
