<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A client's social profile that content is published to: platform,
     * name, how it is published (by hand, or through the Meta Graph API with
     * a connected Page), what it can do and whether its access still works.
     * Tokens stay on the Meta Page record; none are stored here.
     */
    public function up(): void
    {
        Schema::create('social_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 30);
            $table->string('name', 150);
            $table->string('handle', 150)->nullable();
            $table->string('external_id', 100)->nullable();
            $table->string('publisher', 30);
            $table->foreignId('meta_page_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 30);
            $table->json('capabilities')->nullable();
            $table->json('scopes')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->unsignedSmallInteger('daily_limit')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'workspace_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_accounts');
    }
};
