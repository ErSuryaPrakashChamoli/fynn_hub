<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The sender IDs (headers) an entity registered on DLT, each for one
     * category of message: promotional, service or transactional.
     */
    public function up(): void
    {
        Schema::create('sms_headers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->foreignId('dlt_entity_id')->constrained()->cascadeOnDelete();
            $table->string('header', 6);
            $table->string('category', 20);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'header']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sms_headers');
    }
};
