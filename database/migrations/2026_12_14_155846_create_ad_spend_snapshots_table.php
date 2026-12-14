<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One campaign's figures for one day, as the ad platform reported them,
     * with where they came from (import or API) and when. A later import
     * or sync of the same day and campaign replaces the figures.
     *
     * `campaign_key`: the platform's campaign id, or "name:" and the
     * lower-cased name when the export has no id.
     */
    public function up(): void
    {
        Schema::create('ad_spend_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('campaign_key', 150);
            $table->string('campaign_id', 100)->nullable();
            $table->string('campaign_name')->nullable();
            $table->decimal('spend', 14, 2)->default(0);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->unsignedInteger('reported_leads')->default(0);
            $table->char('currency', 3);
            $table->string('source', 30);
            $table->foreignId('ad_spend_import_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('fetched_at');
            $table->timestamps();

            $table->unique(['ad_account_id', 'date', 'campaign_key']);
            $table->index(['organization_id', 'workspace_id', 'date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ad_spend_snapshots');
    }
};
