<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every file ever uploaded for an asset, kept with its checksum and the
     * result of its malware scan. A version is served only once it is clean.
     */
    public function up(): void
    {
        Schema::create('asset_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('asset_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('disk', 40);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('scan_status', 20);
            $table->timestamp('scanned_at')->nullable();
            $table->string('scan_detail', 500)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['asset_id', 'number']);
            $table->index(['organization_id', 'sha256']);
            $table->index(['organization_id', 'scan_status']);
        });

        Schema::table('assets', function (Blueprint $table) {
            $table->foreign('current_version_id')->references('id')->on('asset_versions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropForeign(['current_version_id']);
        });

        Schema::dropIfExists('asset_versions');
    }
};
