<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * People at a client the agency works with (not end customers, which
     * are `contacts`). Email and phone are encrypted.
     */
    public function up(): void
    {
        Schema::create('client_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('designation', 100)->nullable();
            $table->text('email')->nullable();
            $table->text('phone')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('receives_reports')->default(false);
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'workspace_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_contacts');
    }
};
