<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A creator in a campaign: the agreed fee and terms, when the contract
     * was signed, what has been paid, and the tracking code (UTM content)
     * of the creator's link.
     */
    public function up(): void
    {
        Schema::create('creator_collaborations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('creator_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('creator_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('shortlisted');
            $table->decimal('fee', 14, 2)->nullable();
            $table->text('terms')->nullable();
            $table->date('signed_on')->nullable();
            $table->string('tracking_code', 50);
            $table->decimal('amount_paid', 14, 2)->default(0);
            $table->date('paid_on')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['creator_campaign_id', 'creator_id']);
            $table->unique(['creator_campaign_id', 'tracking_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_collaborations');
    }
};
