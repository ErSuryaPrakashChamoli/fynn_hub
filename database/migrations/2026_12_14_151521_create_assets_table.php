<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The asset library: one record per creative asset of a client (image,
     * video, document…), with its metadata, tags, usage rights and their
     * expiry. Its files are the versions; the current version is the
     * latest one that passed the malware scan.
     */
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('type', 20);
            $table->json('tags')->nullable();
            $table->string('rights', 30);
            $table->string('rights_holder', 200)->nullable();
            $table->string('license_reference', 200)->nullable();
            $table->date('rights_expire_on')->nullable();
            $table->boolean('shared_with_client')->default(false);
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'workspace_id', 'type']);
            $table->index(['organization_id', 'rights_expire_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
    }
};
