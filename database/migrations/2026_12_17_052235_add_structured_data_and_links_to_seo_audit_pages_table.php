<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The structured data types (JSON-LD) found on an audited page, and the
     * pages of the same site it links to, so links to pages that do not
     * work can be named.
     */
    public function up(): void
    {
        Schema::table('seo_audit_pages', function (Blueprint $table) {
            $table->json('structured_data_types')->nullable()->after('images_without_alt');
            $table->json('internal_links')->nullable()->after('structured_data_types');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('seo_audit_pages', function (Blueprint $table) {
            $table->dropColumn(['structured_data_types', 'internal_links']);
        });
    }
};
