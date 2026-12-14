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
        Schema::create('lead_sources', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('channel', 30);
            $table->string('driver', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('distribute_to_lms')->default(true);
            $table->json('settings')->nullable();
            $table->text('description')->nullable();
            $table->timestamp('last_lead_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_sources');
    }
};
