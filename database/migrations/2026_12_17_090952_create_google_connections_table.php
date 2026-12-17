<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Google accounts a member connected through FLI's OAuth client, one
     * row per organization and Google account (`google_subject` is Google's
     * ID for the account). The email and tokens are stored encrypted.
     */
    public function up(): void
    {
        Schema::create('google_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('google_subject', 64);
            $table->text('google_email');
            $table->json('scopes');
            $table->text('refresh_token')->nullable();
            $table->text('access_token')->nullable();
            $table->timestamp('access_token_expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('connected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'google_subject'], 'google_connections_account_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_connections');
    }
};
