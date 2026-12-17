<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a cross-channel campaign is made of: an ad campaign, ad set or
     * ad (by the keys spend is stored under, with an optional budget), a
     * UTM campaign value, a message campaign, a creator campaign or a
     * content item. `link_key` names the linked thing, so it belongs to
     * one campaign of a workspace at most.
     */
    public function up(): void
    {
        Schema::create('marketing_campaign_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('marketing_campaign_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('link_key', 500);
            $table->string('label');
            $table->foreignId('ad_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('campaign_key', 150)->default('');
            $table->string('adset_key', 150)->default('');
            $table->string('ad_key', 150)->default('');
            $table->string('utm_campaign', 150)->nullable();
            $table->foreignId('campaign_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('creator_campaign_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('content_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('budget', 14, 2)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'link_key']);
            $table->index(['marketing_campaign_id', 'kind']);
            $table->index(['ad_account_id', 'campaign_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('marketing_campaign_channels');
    }
};
