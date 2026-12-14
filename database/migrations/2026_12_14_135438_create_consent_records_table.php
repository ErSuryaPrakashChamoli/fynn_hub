<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An append-only ledger of what each person agreed to (or refused, or
     * withdrew), for which purpose and channel, with the wording and evidence.
     * A person's current consent is their latest record.
     */
    public function up(): void
    {
        Schema::create('consent_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_submission_id')->nullable()->constrained()->nullOnDelete();
            $table->string('purpose', 30);
            $table->string('channel', 20);
            $table->string('status', 20);
            $table->string('source', 30);
            $table->text('wording')->nullable();
            $table->json('evidence')->nullable();
            $table->timestamp('captured_at');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'contact_id', 'purpose', 'captured_at'], 'consent_records_contact_purpose_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consent_records');
    }
};
