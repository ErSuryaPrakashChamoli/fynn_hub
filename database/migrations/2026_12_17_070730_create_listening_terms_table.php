<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hashtags, handles and words tracked for a client: its own, or a
     * competitor's when `competitor` names one. `normalized` is the term in
     * lower case, so a client tracks each term once.
     */
    public function up(): void
    {
        Schema::create('listening_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('term', 100);
            $table->string('normalized', 100);
            $table->string('competitor', 150)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'normalized']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('listening_terms');
    }
};
