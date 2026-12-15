<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A keyword's position on one day, as a rank tracker or Search Console
     * reported it. `position` null: not in the results checked.
     */
    public function up(): void
    {
        Schema::create('seo_rankings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('seo_keyword_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('position', 6, 1)->nullable();
            $table->string('url', 500)->nullable();
            $table->unsignedInteger('search_volume')->nullable();
            $table->string('source', 30);
            $table->timestamps();

            $table->unique(['seo_keyword_id', 'date', 'source']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('seo_rankings');
    }
};
