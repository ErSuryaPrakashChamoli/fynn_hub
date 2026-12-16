<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Clicks on the links in marketing emails: one row per click, with the
     * link's address, and on the message the time of its first click.
     * Opens are not tracked.
     */
    public function up(): void
    {
        Schema::table('marketing_messages', function (Blueprint $table) {
            $table->timestamp('first_clicked_at')->nullable()->after('sent_at');
        });

        Schema::create('marketing_clicks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('marketing_message_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->timestamp('clicked_at');

            $table->index(['organization_id', 'clicked_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('marketing_clicks');

        Schema::table('marketing_messages', function (Blueprint $table) {
            $table->dropColumn('first_clicked_at');
        });
    }
};
