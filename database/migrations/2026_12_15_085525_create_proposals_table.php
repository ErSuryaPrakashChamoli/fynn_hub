<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Priced proposals to prospects and clients, and how they were
     * answered.
     */
    public function up(): void
    {
        Schema::create('proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('prospect_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('status', 20)->default('draft');
            $table->string('currency', 3);
            $table->date('valid_until');
            $table->date('starts_on')->nullable();
            $table->text('introduction')->nullable();
            $table->text('terms')->nullable();
            $table->decimal('monthly_total', 14, 2)->default(0);
            $table->decimal('one_time_total', 14, 2)->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->text('sent_to')->nullable();
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('responded_at')->nullable();
            $table->string('accepted_by_name', 200)->nullable();
            $table->string('response_note', 500)->nullable();
            $table->string('response_ip', 45)->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'valid_until']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('proposals');
    }
};
