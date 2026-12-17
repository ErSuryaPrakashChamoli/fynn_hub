<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the provider later reported about a sent message: delivered to
     * the phone, read, and when the person first replied. Status reports
     * find their message by the provider's message ID.
     */
    public function up(): void
    {
        Schema::table('marketing_messages', function (Blueprint $table) {
            $table->timestamp('delivered_at')->nullable()->after('sent_at');
            $table->timestamp('read_at')->nullable()->after('delivered_at');
            $table->timestamp('replied_at')->nullable()->after('read_at');
            $table->index(['provider', 'provider_message_id'], 'marketing_messages_provider_message_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('marketing_messages', function (Blueprint $table) {
            $table->dropIndex('marketing_messages_provider_message_index');
            $table->dropColumn(['delivered_at', 'read_at', 'replied_at']);
        });
    }
};
