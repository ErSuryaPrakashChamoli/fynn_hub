<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The connected Meta Page a Facebook or Instagram review source reads
     * its comments and mentions from (an Instagram source through the
     * Instagram account linked to the Page).
     */
    public function up(): void
    {
        Schema::table('reputation_sources', function (Blueprint $table) {
            $table->foreignId('meta_page_id')->nullable()->after('gbp_last_error')->constrained()->nullOnDelete();
            $table->timestamp('meta_imported_at')->nullable()->after('meta_page_id');
            $table->string('meta_last_error', 500)->nullable()->after('meta_imported_at');
        });
    }

    public function down(): void
    {
        Schema::table('reputation_sources', function (Blueprint $table) {
            $table->dropConstrainedForeignId('meta_page_id');
            $table->dropColumn(['meta_imported_at', 'meta_last_error']);
        });
    }
};
