<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A competitor's position for a tracked keyword on a day, imported from
     * a rank tracker export of the competitor's domain. Null: not ranking.
     */
    public function up(): void
    {
        Schema::create('seo_competitor_rankings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('seo_competitor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seo_keyword_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('position', 6, 1)->nullable();
            $table->string('url', 500)->nullable();
            $table->timestamps();

            $table->unique(['seo_competitor_id', 'seo_keyword_id', 'date'], 'seo_competitor_rankings_day_unique');
            $table->index(['seo_keyword_id', 'date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('seo_competitor_rankings');
    }
};
