<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The LinkedIn member or Microsoft Advertising user an ad account's
     * spend is read as, when it comes from that platform's API.
     */
    public function up(): void
    {
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->foreignId('ad_platform_connection_id')->nullable()->after('login_customer_id')->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ad_platform_connection_id');
        });
    }
};
