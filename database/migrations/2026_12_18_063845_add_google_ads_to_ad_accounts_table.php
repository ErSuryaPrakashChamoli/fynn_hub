<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Google Ads account's spend can be read through a connected Google
     * account, directly or through a manager account.
     */
    public function up(): void
    {
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->foreignId('google_connection_id')->nullable()->after('meta_connection_id')->constrained()->nullOnDelete();
            $table->string('login_customer_id', 10)->nullable()->after('google_connection_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('google_connection_id');
            $table->dropColumn('login_customer_id');
        });
    }
};
