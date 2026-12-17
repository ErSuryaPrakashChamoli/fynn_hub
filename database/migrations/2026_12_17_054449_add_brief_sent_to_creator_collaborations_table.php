<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which approved version of the campaign brief a creator was sent, and
     * when.
     */
    public function up(): void
    {
        Schema::table('creator_collaborations', function (Blueprint $table) {
            $table->unsignedInteger('brief_sent_version')->nullable()->after('notes');
            $table->timestamp('brief_sent_at')->nullable()->after('brief_sent_version');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('creator_collaborations', function (Blueprint $table) {
            $table->dropColumn(['brief_sent_version', 'brief_sent_at']);
        });
    }
};
