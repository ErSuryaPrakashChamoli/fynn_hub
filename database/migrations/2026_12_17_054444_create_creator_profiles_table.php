<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A creator's other profiles beyond the main one kept on the creator:
     * a second platform or a second account. A handle on a platform
     * belongs to one creator of the organisation.
     */
    public function up(): void
    {
        Schema::create('creator_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('creator_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('handle', 100);
            $table->string('profile_url', 500)->nullable();
            $table->unsignedBigInteger('followers')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'platform', 'handle']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_profiles');
    }
};
