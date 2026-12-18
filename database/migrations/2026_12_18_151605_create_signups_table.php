<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Businesses that asked for an account and have not all confirmed their
     * email yet. Only a SHA-256 hash of the emailed token is stored. The
     * account and the organization are made when the link is used.
     */
    public function up(): void
    {
        Schema::create('signups', function (Blueprint $table) {
            $table->id();
            $table->string('email')->index();
            $table->string('name');
            $table->string('organization_name', 120);
            $table->string('operating_mode', 20);
            $table->string('timezone', 64);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('terms_accepted_at');
            $table->string('terms_url', 500);
            $table->string('privacy_url', 500);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('signups');
    }
};
