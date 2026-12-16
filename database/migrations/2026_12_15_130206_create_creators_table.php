<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The organisation's creator (influencer) database, shared by all its
     * clients' campaigns. Email and phone are encrypted.
     */
    public function up(): void
    {
        Schema::create('creators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('platform', 20);
            $table->string('handle', 100);
            $table->string('profile_url', 500)->nullable();
            $table->unsignedBigInteger('followers')->nullable();
            $table->string('niche', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('languages', 150)->nullable();
            $table->text('email')->nullable();
            $table->text('phone')->nullable();
            $table->decimal('usual_fee', 14, 2)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'platform', 'handle']);
            $table->index(['organization_id', 'name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creators');
    }
};
