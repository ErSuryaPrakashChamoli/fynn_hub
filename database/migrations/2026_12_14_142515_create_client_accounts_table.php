<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registry of a client's websites, social profiles, ad and analytics
     * accounts, and whether the agency has access. Never holds credentials:
     * those belong to integration connections.
     */
    public function up(): void
    {
        Schema::create('client_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('platform', 30);
            $table->string('name', 150);
            $table->string('url')->nullable();
            $table->string('handle', 100)->nullable();
            $table->string('external_id', 100)->nullable();
            $table->string('access_status', 20);
            $table->string('owned_by', 10)->default('client');
            $table->timestamp('access_verified_at')->nullable();
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'workspace_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_accounts');
    }
};
