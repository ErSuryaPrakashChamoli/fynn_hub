<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inbound_messages', function (Blueprint $table) {
            $table->id();
            $table->ulid('uuid')->unique();
            $table->string('channel', 30);
            $table->foreignId('api_client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_source_id')->nullable()->constrained()->nullOnDelete();
            $table->string('idempotency_key', 191)->nullable();
            $table->string('external_id', 191)->nullable();
            $table->string('event', 100)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->string('method', 10)->default('POST');
            $table->string('path');
            $table->string('ip_address', 45)->nullable();
            $table->json('headers')->nullable();
            $table->longText('body')->nullable();
            $table->timestamp('body_pruned_at')->nullable();
            $table->boolean('signature_valid')->nullable();
            $table->string('status', 20)->index();
            $table->text('status_reason')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('received_at')->index();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamps();
            $table->unique(['api_client_id', 'idempotency_key']);
            $table->unique(['channel', 'external_id']);
            $table->index(['channel', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inbound_messages');
    }
};
