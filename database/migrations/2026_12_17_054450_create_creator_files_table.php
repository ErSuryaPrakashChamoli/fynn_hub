<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Files of creator work, on a private disk and held back until their
     * malware scan passes: attachments of a campaign brief, drafts a
     * creator sends for approval (numbered per piece of content, each with
     * its review), and evidence of an audience report.
     */
    public function up(): void
    {
        Schema::create('creator_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->foreignId('creator_campaign_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('creator_deliverable_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('creator_audience_report_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('version')->nullable();
            $table->string('disk', 50);
            $table->string('path', 500);
            $table->string('file_name', 255);
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('scan_status', 20)->default('not_scanned');
            $table->string('scan_detail', 500)->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->string('note', 1000)->nullable();
            $table->string('review_status', 20)->nullable();
            $table->string('review_note', 1000)->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['creator_deliverable_id', 'version']);
            $table->index(['creator_campaign_id', 'kind']);
            $table->index('scan_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_files');
    }
};
