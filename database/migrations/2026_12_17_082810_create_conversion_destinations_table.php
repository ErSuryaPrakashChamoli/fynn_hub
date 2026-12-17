<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a client's lead progress is reported as conversions: one GA4
     * property, Meta dataset or Google Ads account per platform and client.
     * The secret (GA4 API secret or Meta access token) is stored encrypted;
     * `stages` names the event or conversion action for each stage sent.
     */
    public function up(): void
    {
        Schema::create('conversion_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('account_id', 40);
            $table->text('secret')->nullable();
            $table->string('test_event_code', 40)->nullable();
            $table->json('stages');
            $table->boolean('send_values')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'platform'], 'conversion_destinations_client_platform_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('conversion_destinations');
    }
};
