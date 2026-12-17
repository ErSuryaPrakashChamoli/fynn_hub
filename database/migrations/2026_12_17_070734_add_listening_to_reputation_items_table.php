<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `channel` is where a mention from a listening tool was posted (the
     * tool's own source column), and `competitor` the competitor a mention
     * was about when it named only competitors' terms when it arrived.
     */
    public function up(): void
    {
        Schema::table('reputation_items', function (Blueprint $table) {
            $table->string('channel', 100)->nullable()->after('url');
            $table->string('competitor', 150)->nullable()->after('channel');
            $table->index(['workspace_id', 'competitor', 'published_at'], 'reputation_items_competitor_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reputation_items', function (Blueprint $table) {
            $table->dropIndex('reputation_items_competitor_index');
            $table->dropColumn(['channel', 'competitor']);
        });
    }
};
