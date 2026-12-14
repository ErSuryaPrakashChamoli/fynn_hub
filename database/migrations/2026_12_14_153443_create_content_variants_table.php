<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How approved content is adapted for one social account: its own copy,
     * assets or link, or the master's when left empty.
     */
    public function up(): void
    {
        Schema::create('content_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('content_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained()->cascadeOnDelete();
            $table->text('body')->nullable();
            $table->json('asset_ids')->nullable();
            $table->string('link_url', 500)->nullable();
            $table->timestamps();

            $table->unique(['content_item_id', 'social_account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_variants');
    }
};
