<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('lead_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_submission_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('utm_source')->nullable();
            $table->string('utm_medium')->nullable();
            $table->string('utm_campaign')->nullable()->index();
            $table->string('utm_term')->nullable();
            $table->string('utm_content')->nullable();
            $table->text('page_url')->nullable();
            $table->string('page_path', 500)->nullable();
            $table->text('referrer')->nullable();
            $table->string('platform', 20)->nullable();
            $table->string('campaign_id', 50)->nullable()->index();
            $table->string('campaign_name')->nullable();
            $table->string('adset_id', 50)->nullable();
            $table->string('adset_name')->nullable();
            $table->string('ad_id', 50)->nullable();
            $table->string('ad_name')->nullable();
            $table->string('form_id', 50)->nullable();
            $table->string('form_name')->nullable();
            $table->boolean('is_organic')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_attributions');
    }
};
