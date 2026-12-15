<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One crawl of a project's site: how far it got, the score and the
     * issues found.
     */
    public function up(): void
    {
        Schema::create('seo_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('seo_project_id')->constrained()->cascadeOnDelete();
            $table->string('status', 30);
            $table->unsignedSmallInteger('max_pages');
            $table->unsignedSmallInteger('pages_checked')->default(0);
            $table->unsignedInteger('issues_count')->default(0);
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('summary')->nullable();
            $table->string('error', 1000)->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['seo_project_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('seo_audits');
    }
};
