<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The conversation on a client request. Internal notes are visible to
     * the agency only.
     */
    public function up(): void
    {
        Schema::create('client_request_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('client_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->boolean('is_internal')->default(false);
            $table->timestamps();

            $table->index(['client_request_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_request_comments');
    }
};
