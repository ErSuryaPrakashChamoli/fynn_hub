<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The agency's internal log of calls, meetings, emails and notes with a
     * client or a prospect, with optional follow-ups. Never shown to client
     * users.
     */
    public function up(): void
    {
        Schema::create('client_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('prospect_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('subject', 200);
            $table->text('body')->nullable();
            $table->timestamp('occurred_at');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('follow_up_on')->nullable();
            $table->timestamp('follow_up_done_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'follow_up_on']);
            $table->index(['workspace_id', 'occurred_at']);
            $table->index(['prospect_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_activities');
    }
};
