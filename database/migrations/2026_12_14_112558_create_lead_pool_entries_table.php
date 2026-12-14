<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Leads waiting in an open (or odd-hour) pool. A claim is one
     * conditional update on an open row, so exactly one claimer wins.
     */
    public function up(): void
    {
        Schema::create('lead_pool_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('distribution_decision_id')->nullable()->constrained()->nullOnDelete();
            $table->string('pool', 30);
            $table->string('status', 20);
            $table->timestamp('opened_at');
            $table->timestamp('expires_at');
            $table->string('claimed_by_lms_employee_id', 64)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'expires_at']);
            $table->index(['organization_id', 'claimed_by_lms_employee_id', 'claimed_at'], 'lead_pool_entries_claimer_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_pool_entries');
    }
};
