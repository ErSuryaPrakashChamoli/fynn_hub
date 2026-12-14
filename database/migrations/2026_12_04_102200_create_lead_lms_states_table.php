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
        Schema::create('lead_lms_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('lms_record_type', 50)->nullable();
            $table->string('lms_record_id', 64)->nullable();
            $table->string('lms_lead_id', 64)->nullable();
            $table->string('lms_application_id', 64)->nullable();
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->string('record_status', 30)->nullable();
            $table->string('follow_up_status', 60)->nullable();
            $table->string('eligibility_status', 30)->nullable();
            $table->string('journey_status', 30)->nullable();
            $table->string('underwriting_status', 30)->nullable();
            $table->string('disbursal_status', 30)->nullable();
            $table->string('assignee_lms_id', 64)->nullable();
            $table->string('assignee_name')->nullable();
            $table->string('manager_name')->nullable();
            $table->string('team_leader_name')->nullable();
            $table->string('caller_name')->nullable();
            $table->string('lender')->nullable();
            $table->decimal('approved_amount', 15, 2)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->decimal('disbursed_amount', 15, 2)->nullable();
            $table->timestamp('disbursed_at')->nullable();
            $table->timestamp('last_follow_up_at')->nullable();
            $table->string('last_event_type', 60)->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_lms_states');
    }
};
