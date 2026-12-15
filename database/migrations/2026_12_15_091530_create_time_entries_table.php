<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Members' time per day, with the cost rate it was logged at.
     */
    public function up(): void
    {
        Schema::create('time_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('deliverable_id')->nullable()->constrained()->nullOnDelete();
            $table->date('worked_on');
            $table->unsignedSmallInteger('minutes');
            $table->string('description', 500)->nullable();
            $table->boolean('billable')->default(false);
            $table->decimal('hourly_cost', 10, 2)->nullable();
            $table->string('cost_currency', 3)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'worked_on']);
            $table->index(['organization_id', 'user_id', 'worked_on']);
            $table->index(['organization_id', 'workspace_id', 'worked_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('time_entries');
    }
};
