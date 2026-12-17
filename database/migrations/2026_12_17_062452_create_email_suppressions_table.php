<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Email addresses the organisation no longer sends to: after a hard
     * bounce, a spam complaint, repeated soft bounces, or by hand. Only the
     * keyed hash of the address (as on contacts) and a masked form for
     * reading are kept. A lifted suppression stays as a record.
     */
    public function up(): void
    {
        Schema::create('email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('email_hash', 64);
            $table->string('masked_email', 191)->nullable();
            $table->string('reason', 30);
            $table->string('source', 30);
            $table->string('detail', 500)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('suppressed_at');
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('lift_note', 500)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'email_hash']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_suppressions');
    }
};
