<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ad platform users (LinkedIn members, Microsoft Advertising users) a
     * member connected through FLI's OAuth app for that platform, one row
     * per organization, platform and user (`external_user` is the
     * platform's ID for the user). Tokens are stored encrypted.
     */
    public function up(): void
    {
        Schema::create('ad_platform_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('platform', 20);
            $table->string('external_user', 100);
            $table->string('name', 100);
            $table->json('scopes');
            $table->text('access_token')->nullable();
            $table->timestamp('access_token_expires_at')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('refresh_token_expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('connected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'platform', 'external_user'], 'ad_platform_connections_user_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ad_platform_connections');
    }
};
