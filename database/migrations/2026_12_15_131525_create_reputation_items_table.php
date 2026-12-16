<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A review or mention of a client, with its sentiment and the response
     * to it: a reply drafted, approved, then posted on the platform by hand
     * and recorded, or no response needed. `fingerprint` keeps an item from
     * being recorded twice from the same source.
     */
    public function up(): void
    {
        Schema::create('reputation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reputation_source_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('external_id', 191)->nullable();
            $table->char('fingerprint', 64);
            $table->string('author_name', 150)->nullable();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->string('title', 200)->nullable();
            $table->text('body');
            $table->string('url', 500)->nullable();
            $table->timestamp('published_at');
            $table->string('sentiment', 20);
            $table->string('sentiment_source', 20);
            $table->string('status', 20)->default('new');
            $table->timestamp('response_due_at')->nullable();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reply_draft')->nullable();
            $table->boolean('reply_draft_by_ai')->default(false);
            $table->foreignId('drafted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('reply')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->foreignId('responded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('closed_reason', 500)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['reputation_source_id', 'fingerprint']);
            $table->index(['workspace_id', 'status', 'response_due_at']);
            $table->index(['organization_id', 'published_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reputation_items');
    }
};
