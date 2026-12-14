<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every routing step for a lead: the policy version and strategy used,
     * the candidates and their probabilities, the requested assignee and
     * what the LMS answered. An assignment counts only once confirmed.
     */
    public function up(): void
    {
        Schema::create('distribution_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('distribution_policy_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('distribution_policy_version_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->string('strategy', 40);
            $table->string('outcome', 30);
            $table->string('requested_lms_employee_id', 64)->nullable();
            $table->string('requested_employee_name')->nullable();
            $table->decimal('probability', 7, 4)->nullable();
            $table->json('candidates')->nullable();
            $table->string('reason')->nullable();
            $table->string('confirmed_lms_employee_id', 64)->nullable();
            $table->timestamp('decided_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'outcome']);
            $table->index(['organization_id', 'requested_lms_employee_id', 'decided_at'], 'distribution_decisions_employee_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distribution_decisions');
    }
};
