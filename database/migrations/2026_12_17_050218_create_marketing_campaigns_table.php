<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One campaign across channels (ads, links, messages, creators and
     * content), with its budget and what a confirmed outcome is worth:
     * a fixed amount per disbursed loan and/or a share of the amount
     * disbursed.
     */
    public function up(): void
    {
        Schema::create('marketing_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('objective', 500)->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->char('currency', 3);
            $table->decimal('budget', 14, 2)->nullable();
            $table->decimal('outcome_value_fixed', 14, 2)->nullable();
            $table->decimal('outcome_value_percent', 6, 3)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'name']);
            $table->index(['organization_id', 'starts_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('marketing_campaigns');
    }
};
