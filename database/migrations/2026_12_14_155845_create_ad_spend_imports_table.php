<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A spreadsheet of daily spend exported from an ad platform (Meta Ads
     * Manager, Google Ads, LinkedIn Campaign Manager…), its column mapping
     * and the outcome of each row.
     */
    public function up(): void
    {
        Schema::create('ad_spend_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('file_name');
            $table->string('file_path');
            $table->char('file_hash', 64);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('format', 10);
            $table->json('headers');
            $table->json('column_map')->nullable();
            $table->string('status', 30);
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('imported_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->json('errors')->nullable();
            $table->date('date_from')->nullable();
            $table->date('date_until')->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['ad_account_id', 'file_hash']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ad_spend_imports');
    }
};
