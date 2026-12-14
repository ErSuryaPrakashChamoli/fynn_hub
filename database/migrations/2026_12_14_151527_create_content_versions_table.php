<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each draft submitted for review, kept unchanged: the copy, the assets
     * used and what changed since the previous version.
     */
    public function up(): void
    {
        Schema::create('content_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('content_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->text('body')->nullable();
            $table->json('asset_ids')->nullable();
            $table->string('notes', 1000)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['content_item_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_versions');
    }
};
