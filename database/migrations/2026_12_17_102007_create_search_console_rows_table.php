<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The most clicked search queries and pages of an SEO project per day,
     * as imported from the Search Console API.
     */
    public function up(): void
    {
        Schema::create('search_console_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('seo_project_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('dimension', 10);
            $table->text('value');
            $table->char('value_hash', 64);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('position', 8, 2)->nullable();
            $table->timestamps();

            $table->unique(['seo_project_id', 'date', 'dimension', 'value_hash'], 'search_console_rows_unique');
            $table->index(['seo_project_id', 'dimension', 'date'], 'search_console_rows_report');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_console_rows');
    }
};
