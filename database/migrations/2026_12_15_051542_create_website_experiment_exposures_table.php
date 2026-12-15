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
        Schema::create('website_experiment_exposures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('website_experiment_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_id', 40);
            $table->string('variant_key', 32);
            $table->timestamp('first_seen_at', 6);

            $table->unique(['website_experiment_id', 'visitor_id'], 'experiment_exposures_visitor_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('website_experiment_exposures');
    }
};
