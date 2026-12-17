<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A keyword's check waiting at the rank-check provider (its task),
     * when it was sent, when the keyword was last checked, and why its
     * last check failed.
     */
    public function up(): void
    {
        Schema::table('seo_keywords', function (Blueprint $table) {
            $table->string('rank_task_id', 64)->nullable()->after('is_active');
            $table->timestamp('rank_task_posted_at')->nullable()->after('rank_task_id');
            $table->timestamp('rank_checked_at')->nullable()->after('rank_task_posted_at');
            $table->string('rank_last_error', 300)->nullable()->after('rank_checked_at');
            $table->index(['seo_project_id', 'rank_task_id']);
        });
    }

    public function down(): void
    {
        Schema::table('seo_keywords', function (Blueprint $table) {
            $table->dropIndex(['seo_project_id', 'rank_task_id']);
            $table->dropColumn(['rank_task_id', 'rank_task_posted_at', 'rank_checked_at', 'rank_last_error']);
        });
    }
};
