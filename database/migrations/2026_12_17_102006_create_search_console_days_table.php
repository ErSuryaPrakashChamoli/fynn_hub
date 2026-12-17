<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An SEO project's Google Search totals per day, as imported from the
     * Search Console API.
     */
    public function up(): void
    {
        Schema::create('search_console_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('seo_project_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('position', 8, 2)->nullable();
            $table->timestamps();

            $table->unique(['seo_project_id', 'date'], 'search_console_days_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_console_days');
    }
};
