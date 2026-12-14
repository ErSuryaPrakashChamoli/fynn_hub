<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A piece of content from idea to approval: brief, format, target
     * platforms, planned publication date, the people producing and
     * reviewing it, the current draft and its assets. Publishing is tracked
     * separately.
     */
    public function up(): void
    {
        Schema::create('content_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('deliverable_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 200);
            $table->string('format', 30);
            $table->string('stage', 30);
            $table->string('objective', 255)->nullable();
            $table->text('brief')->nullable();
            $table->json('platforms')->nullable();
            $table->text('body')->nullable();
            $table->json('asset_ids')->nullable();
            $table->date('planned_publish_on')->nullable();
            $table->date('due_on')->nullable();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('requires_client_approval')->default(true);
            $table->unsignedInteger('current_version')->default(0);
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'workspace_id', 'stage']);
            $table->index(['organization_id', 'planned_publish_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_items');
    }
};
