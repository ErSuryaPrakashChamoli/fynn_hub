<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A client's brands and their guidelines (voice, colours, fonts, rules).
     * Guideline files are client documents linked to the brand.
     */
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('tagline')->nullable();
            $table->text('description')->nullable();
            $table->text('tone_of_voice')->nullable();
            $table->json('colors')->nullable();
            $table->json('fonts')->nullable();
            $table->text('guidelines')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'workspace_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brands');
    }
};
