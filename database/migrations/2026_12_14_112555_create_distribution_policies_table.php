<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Distribution policies: which strategy routes which leads, by priority.
     * Every change creates an immutable version, so each decision can name
     * the exact rules it followed.
     */
    public function up(): void
    {
        Schema::create('distribution_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('is_active')->default(false);
            $table->string('strategy', 40);
            $table->json('settings')->nullable();
            $table->json('conditions')->nullable();
            $table->string('fallback_strategy', 40)->default('lms_direct');
            $table->unsignedInteger('current_version')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'is_active', 'priority']);
        });

        Schema::create('distribution_policy_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('distribution_policy_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('strategy', 40);
            $table->json('settings')->nullable();
            $table->json('conditions')->nullable();
            $table->string('fallback_strategy', 40);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['distribution_policy_id', 'version'], 'distribution_policy_versions_policy_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distribution_policy_versions');
        Schema::dropIfExists('distribution_policies');
    }
};
