<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Units of work owed to a client in a month (a post, a reel, an
     * article, a report...), planned from an agreement's commitments or
     * added by hand, and tracked from planned to published.
     */
    public function up(): void
    {
        Schema::create('deliverables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_agreement_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 30);
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->date('period_start');
            $table->date('due_on')->nullable();
            $table->string('status', 20);
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('revision_count')->default(0);
            $table->text('last_feedback')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->string('published_url', 500)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'workspace_id', 'period_start']);
            $table->index(['organization_id', 'status', 'due_on']);
            $table->index(['assigned_to_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliverables');
    }
};
