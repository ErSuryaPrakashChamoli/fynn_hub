<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which tracked terms a review or mention contains. Removing a term
     * removes its matches; the reviews and mentions stay.
     */
    public function up(): void
    {
        Schema::create('listening_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('reputation_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('listening_term_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['reputation_item_id', 'listening_term_id'], 'listening_matches_item_term_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('listening_matches');
    }
};
