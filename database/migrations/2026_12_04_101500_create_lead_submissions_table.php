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
        Schema::create('lead_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_source_id')->constrained()->restrictOnDelete();
            $table->foreignId('inbound_message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_id', 191)->nullable();
            $table->string('event', 50)->default('lead.created');
            $table->string('form_type', 100)->nullable();
            $table->string('form_name')->nullable();
            $table->boolean('is_duplicate')->default(false)->index();
            $table->longText('payload')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('received_at')->index();
            $table->timestamps();
            $table->unique(['lead_source_id', 'external_id', 'event']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_submissions');
    }
};
