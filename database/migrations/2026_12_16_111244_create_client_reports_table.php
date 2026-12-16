<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Monthly reports for a client (or brand): the month's figures, frozen
     * from FynnHub's own records when the report is prepared, and a written
     * summary the team writes (an AI draft may start it). The client sees a
     * report only once a member has published it.
     */
    public function up(): void
    {
        Schema::create('client_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->string('status', 20);
            $table->json('figures');
            $table->text('summary')->nullable();
            $table->timestamp('figures_at');
            $table->foreignId('prepared_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'month']);
            $table->index(['organization_id', 'status', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_reports');
    }
};
