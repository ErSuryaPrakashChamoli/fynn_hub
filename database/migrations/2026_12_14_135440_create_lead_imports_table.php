<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A spreadsheet of leads uploaded by a member. The file is kept only
     * until it has been processed; the per-row results stay.
     */
    public function up(): void
    {
        Schema::create('lead_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_source_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('file_name');
            $table->string('file_path', 500)->nullable();
            $table->char('file_hash', 64);
            $table->unsignedBigInteger('file_size');
            $table->string('format', 10);
            $table->json('headers');
            $table->json('column_map')->nullable();
            $table->boolean('consent_declared')->default(false);
            $table->text('consent_wording')->nullable();
            $table->string('status', 20);
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('created_rows')->default(0);
            $table->unsignedInteger('repeat_rows')->default(0);
            $table->unsignedInteger('already_imported_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->string('error', 1000)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'created_at']);
            $table->index(['organization_id', 'lead_source_id', 'file_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_imports');
    }
};
