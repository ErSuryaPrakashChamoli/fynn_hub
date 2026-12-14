<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Proposals, quotations, contracts, agreements and other files of a
     * client or a prospect, stored on a private disk, with expiry and
     * renewal reminders.
     */
    public function up(): void
    {
        Schema::create('client_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('prospect_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30);
            $table->string('title', 200);
            $table->string('status', 20);
            $table->string('disk', 30);
            $table->string('path', 500);
            $table->string('file_name');
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->char('sha256', 64);
            $table->boolean('shared_with_client')->default(false);
            $table->date('effective_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->unsignedSmallInteger('renewal_notice_days')->nullable();
            $table->timestamp('renewal_alerted_at')->nullable();
            $table->decimal('value', 14, 2)->nullable();
            $table->char('currency', 3)->default('INR');
            $table->string('notes', 1000)->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'expires_on']);
            $table->index(['organization_id', 'workspace_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_documents');
    }
};
