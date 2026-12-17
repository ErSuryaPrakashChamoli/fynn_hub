<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Google PageSpeed Insights check of a page, on mobile or desktop: the
     * Lighthouse lab figures and, when Google has enough visits, the Core
     * Web Vitals real visitors had (for the page or, failing that, the
     * whole site). Times are in milliseconds.
     */
    public function up(): void
    {
        Schema::create('seo_speed_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seo_project_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);
            $table->string('strategy', 10);
            $table->string('status', 20);
            $table->unsignedTinyInteger('performance_score')->nullable();
            $table->unsignedInteger('lab_lcp_ms')->nullable();
            $table->decimal('lab_cls', 6, 3)->nullable();
            $table->unsignedInteger('lab_tbt_ms')->nullable();
            $table->unsignedInteger('lab_fcp_ms')->nullable();
            $table->unsignedInteger('lab_speed_index_ms')->nullable();
            $table->string('field_scope', 10)->nullable();
            $table->string('field_category', 20)->nullable();
            $table->unsignedInteger('field_lcp_ms')->nullable();
            $table->unsignedInteger('field_inp_ms')->nullable();
            $table->decimal('field_cls', 6, 3)->nullable();
            $table->string('error', 1000)->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->index(['seo_project_id', 'strategy', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('seo_speed_checks');
    }
};
