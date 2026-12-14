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
        Schema::create('meta_connections', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('business_id', 50)->nullable();
            $table->text('access_token');
            $table->string('token_type', 20)->default('system_user');
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('data_access_expires_at')->nullable();
            $table->json('scopes')->nullable();
            $table->string('status', 20)->default('unchecked');
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_error')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('meta_connections');
    }
};
