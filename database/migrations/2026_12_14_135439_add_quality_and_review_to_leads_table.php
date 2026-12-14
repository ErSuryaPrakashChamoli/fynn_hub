<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The lead's intake quality score (with the factors behind it) and its
     * place in the manual review queue.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedTinyInteger('quality_score')->nullable()->after('assignment_status');
            $table->json('quality_factors')->nullable()->after('quality_score');
            $table->string('review_status', 20)->nullable()->after('quality_factors');
            $table->string('review_reason', 40)->nullable()->after('review_status');
            $table->string('review_rejection_reason', 30)->nullable()->after('review_reason');
            $table->string('review_note', 500)->nullable()->after('review_rejection_reason');
            $table->foreignId('reviewed_by_user_id')->nullable()->after('review_note')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by_user_id');

            $table->index(['organization_id', 'review_status']);
            $table->index(['organization_id', 'quality_score']);
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'review_status']);
            $table->dropIndex(['organization_id', 'quality_score']);
            $table->dropConstrainedForeignId('reviewed_by_user_id');
            $table->dropColumn(['quality_score', 'quality_factors', 'review_status', 'review_reason', 'review_rejection_reason', 'review_note', 'reviewed_at']);
        });
    }
};
