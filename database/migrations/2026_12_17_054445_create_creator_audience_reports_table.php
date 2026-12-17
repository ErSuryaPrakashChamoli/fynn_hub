<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who follows a creator's profile, as of a day and from a stated
     * source: followers, average views, engagement rate, gender and age
     * split, top cities and the share in India. Percentages 0–100.
     */
    public function up(): void
    {
        Schema::create('creator_audience_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('creator_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('handle', 100);
            $table->date('as_of');
            $table->string('source', 20);
            $table->unsignedBigInteger('followers')->nullable();
            $table->unsignedBigInteger('average_views')->nullable();
            $table->decimal('engagement_rate', 5, 2)->nullable();
            $table->decimal('female_percent', 5, 2)->nullable();
            $table->decimal('male_percent', 5, 2)->nullable();
            $table->json('age_bands')->nullable();
            $table->json('top_cities')->nullable();
            $table->decimal('india_percent', 5, 2)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['creator_id', 'platform', 'as_of']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_audience_reports');
    }
};
