<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the mail system later reported about a sent email: bounced
     * (hard or soft) or marked as spam, and when.
     */
    public function up(): void
    {
        Schema::table('marketing_messages', function (Blueprint $table) {
            $table->string('feedback', 20)->nullable()->after('sent_at');
            $table->timestamp('feedback_at')->nullable()->after('feedback');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('marketing_messages', function (Blueprint $table) {
            $table->dropColumn(['feedback', 'feedback_at']);
        });
    }
};
