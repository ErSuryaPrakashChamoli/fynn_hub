<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One page checked by an audit: what was found on it and its issues
     * ([{code, severity, message}]).
     */
    public function up(): void
    {
        Schema::create('seo_audit_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('seo_audit_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('redirect_to', 500)->nullable();
            $table->string('title', 500)->nullable();
            $table->string('meta_description', 1000)->nullable();
            $table->unsignedSmallInteger('h1_count')->default(0);
            $table->string('canonical', 500)->nullable();
            $table->boolean('noindex')->default(false);
            $table->unsignedInteger('word_count')->default(0);
            $table->unsignedSmallInteger('images_without_alt')->default(0);
            $table->unsignedInteger('response_ms')->nullable();
            $table->json('issues')->nullable();
            $table->unsignedSmallInteger('issues_count')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('seo_audit_pages');
    }
};
