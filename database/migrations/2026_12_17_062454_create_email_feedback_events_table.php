<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the mail system reported about messages to an address: a hard
     * or soft bounce or a spam complaint, from an imported provider list
     * (and later the provider's webhook), with the message it concerns when
     * known. `external_id` is the provider's event or a row fingerprint, so
     * the same report is kept once.
     */
    public function up(): void
    {
        Schema::create('email_feedback_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('email_hash', 64);
            $table->string('type', 20);
            $table->string('source', 30);
            $table->string('external_id', 191);
            $table->string('detail', 500)->nullable();
            $table->timestamp('occurred_at');
            $table->foreignId('marketing_message_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'source', 'external_id']);
            $table->index(['organization_id', 'email_hash', 'type', 'occurred_at'], 'email_feedback_events_address_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_feedback_events');
    }
};
