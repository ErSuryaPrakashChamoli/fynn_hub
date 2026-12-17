<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sites a client competes with in search, by domain (lower case, no
     * "www.").
     */
    public function up(): void
    {
        Schema::create('seo_competitors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seo_project_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 190);
            $table->string('name', 150)->nullable();
            $table->timestamps();

            $table->unique(['seo_project_id', 'domain']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('seo_competitors');
    }
};
