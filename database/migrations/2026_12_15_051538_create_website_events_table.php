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
        Schema::create('website_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('website_id')->constrained()->cascadeOnDelete();
            $table->timestamp('occurred_at', 6);
            $table->string('event', 30);
            $table->string('visitor_id', 40);
            $table->string('session_id', 40);
            $table->string('path', 500);
            $table->string('form_key', 100)->nullable();
            $table->string('label', 150)->nullable();
            $table->string('utm_source', 150)->nullable();
            $table->string('utm_medium', 150)->nullable();
            $table->string('utm_campaign', 150)->nullable();
            $table->string('utm_content', 150)->nullable();
            $table->string('utm_term', 150)->nullable();
            $table->string('referrer_host', 253)->nullable();
            $table->string('device', 10);
            $table->string('experiment_key', 64)->nullable();
            $table->string('variant_key', 32)->nullable();

            $table->index(['website_id', 'occurred_at']);
            $table->index(['website_id', 'event', 'occurred_at']);
            $table->index(['website_id', 'visitor_id']);
            $table->index(['website_id', 'session_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('website_events');
    }
};
