<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A client's WhatsApp Business phone number on Meta's Cloud API: the
     * phone number ID messages are sent from, its business account (WABA)
     * and the access token that may send for it (stored encrypted). What
     * Meta last reported about the number is kept with when it was checked.
     */
    public function up(): void
    {
        Schema::create('whatsapp_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('phone_number_id', 30)->unique();
            $table->string('business_account_id', 30)->index();
            $table->string('display_phone_number', 30)->nullable();
            $table->string('verified_name', 150)->nullable();
            $table->text('access_token');
            $table->string('quality_rating', 20)->nullable();
            $table->string('connection_status', 30)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_numbers');
    }
};
