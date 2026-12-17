<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Production tasks of a content item (caption, script, design, video
     * edit), each with an assignee, a due date and a status.
     */
    public function up(): void
    {
        Schema::create('content_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('content_item_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('title', 200)->nullable();
            $table->string('status', 20);
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->decimal('estimated_hours', 6, 2)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['content_item_id', 'status']);
            $table->index(['organization_id', 'assignee_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_tasks');
    }
};
