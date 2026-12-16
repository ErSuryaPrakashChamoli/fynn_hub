<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Files FFmpeg makes from a clean video: a thumbnail, a short preview
     * and the 9:16, 1:1 and 16:9 versions platforms ask for. One row per
     * file and version, written when the work is queued, so the panel can
     * show what is still processing and why a file failed. The uploaded
     * original is never changed.
     */
    public function up(): void
    {
        Schema::create('asset_renditions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('asset_version_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->string('disk', 40)->nullable();
            $table->string('path')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['asset_version_id', 'kind']);
            $table->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_renditions');
    }
};
