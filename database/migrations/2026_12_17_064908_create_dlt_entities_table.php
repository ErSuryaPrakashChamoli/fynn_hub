<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A business registered as a principal entity on an Indian operator's
     * DLT platform, which commercial SMS must name: the client (or the
     * organisation itself) whose SMS are sent. The links and call-back
     * numbers it registered there as calls to action are the only ones a
     * message's variables may carry.
     */
    public function up(): void
    {
        Schema::create('dlt_entities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('entity_id', 30);
            $table->json('registered_links')->nullable();
            $table->json('registered_numbers')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'entity_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dlt_entities');
    }
};
