<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the AI drafted about a set of marketing figures, kept with those
     * figures so a member can check it, and who did. A note without a
     * workspace covers every client of the organization.
     */
    public function up(): void
    {
        Schema::create('analysis_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('title', 200);
            $table->nullableMorphs('subject');
            $table->date('period_from')->nullable();
            $table->date('period_until')->nullable();
            $table->json('figures');
            $table->text('body');
            $table->timestamp('checked_at')->nullable();
            $table->foreignId('checked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('analysis_notes');
    }
};
