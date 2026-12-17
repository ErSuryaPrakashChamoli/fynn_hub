<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A website's GA4 figures per day, channel group, source and medium,
     * as imported from the GA4 Data API. `dimensions_hash` keys the three
     * exactly: GA4 keeps "google" and "Google" apart, which a
     * case-insensitive index would not.
     */
    public function up(): void
    {
        Schema::create('google_analytics_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('website_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('channel_group', 60);
            $table->string('source', 191);
            $table->string('medium', 100);
            $table->char('dimensions_hash', 64);
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('new_users')->default(0);
            $table->unsignedInteger('page_views')->default(0);
            $table->unsignedInteger('engaged_sessions')->default(0);
            $table->decimal('key_events', 14, 2)->default(0);
            $table->timestamps();

            $table->unique(['website_id', 'date', 'dimensions_hash'], 'google_analytics_days_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_analytics_days');
    }
};
