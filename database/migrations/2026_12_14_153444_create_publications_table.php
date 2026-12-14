<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One scheduled post of approved content to one social account, with
     * exactly what is sent, its attempts, the platform's post id and link,
     * and the latest engagement figures. Kept apart from production stages.
     */
    public function up(): void
    {
        Schema::create('publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('content_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('content_version');
            $table->string('mode', 20);
            $table->string('status', 30);
            $table->timestamp('scheduled_for');
            $table->json('payload');
            $table->uuid('idempotency_key')->unique();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->string('external_post_id', 191)->nullable();
            $table->string('external_url', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metrics')->nullable();
            $table->timestamp('metrics_updated_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'scheduled_for']);
            $table->index(['social_account_id', 'published_at']);
            $table->index(['content_item_id', 'social_account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('publications');
    }
};
