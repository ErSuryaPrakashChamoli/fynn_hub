<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A client's campaign with creators. Its tracking code is the UTM
     * campaign of the creators' links, unique in the organisation, so the
     * leads they bring are counted against it.
     */
    public function up(): void
    {
        Schema::create('creator_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('objective', 500)->nullable();
            $table->string('status', 20)->default('planning');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->decimal('budget', 14, 2)->nullable();
            $table->char('currency', 3);
            $table->string('tracking_code', 50);
            $table->string('landing_url', 500)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'tracking_code']);
            $table->index(['workspace_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_campaigns');
    }
};
