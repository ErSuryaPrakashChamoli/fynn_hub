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
        Schema::create('lms_status_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('field', 40);
            $table->string('lms_value', 60);
            $table->string('label');
            $table->string('milestone', 30)->nullable();
            $table->string('outcome', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['field', 'lms_value']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lms_status_mappings');
    }
};
