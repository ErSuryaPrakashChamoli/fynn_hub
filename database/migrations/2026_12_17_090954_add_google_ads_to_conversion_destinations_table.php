<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Google Ads destination sends through a connected Google account,
     * optionally signing in through a manager account.
     */
    public function up(): void
    {
        Schema::table('conversion_destinations', function (Blueprint $table) {
            $table->foreignId('google_connection_id')->nullable()->after('secret')->constrained()->restrictOnDelete();
            $table->string('login_account_id', 20)->nullable()->after('google_connection_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('conversion_destinations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('google_connection_id');
            $table->dropColumn('login_account_id');
        });
    }
};
