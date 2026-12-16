<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Content a creator owes in a campaign, with its link once published.
     * Metrics are kept twice: as the creator reported them, and as a member
     * checked them against the platform's own figures.
     */
    public function up(): void
    {
        Schema::create('creator_deliverables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('creator_collaboration_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('format', 20);
            $table->string('title', 150);
            $table->date('due_on')->nullable();
            $table->string('status', 20)->default('planned');
            $table->string('published_url', 500)->nullable();
            $table->date('published_on')->nullable();
            $table->unsignedBigInteger('reported_views')->nullable();
            $table->unsignedBigInteger('reported_reach')->nullable();
            $table->unsignedBigInteger('reported_engagements')->nullable();
            $table->unsignedBigInteger('reported_clicks')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->unsignedBigInteger('verified_views')->nullable();
            $table->unsignedBigInteger('verified_reach')->nullable();
            $table->unsignedBigInteger('verified_engagements')->nullable();
            $table->unsignedBigInteger('verified_clicks')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('verification_note', 500)->nullable();
            $table->timestamps();

            $table->index(['creator_collaboration_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_deliverables');
    }
};
