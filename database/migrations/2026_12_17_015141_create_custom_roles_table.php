<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Roles an organization defines itself from the fixed permission list
     * (content writer, designer, video editor...). A membership or an
     * invitation with the `custom` role points at one. A role in use cannot
     * be deleted.
     */
    public function up(): void
    {
        Schema::create('custom_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->text('description')->nullable();
            $table->json('permissions');
            $table->timestamps();

            $table->unique(['organization_id', 'name']);
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->foreignId('custom_role_id')->nullable()->after('role')->constrained('custom_roles')->restrictOnDelete();
        });

        Schema::table('invitations', function (Blueprint $table) {
            $table->foreignId('custom_role_id')->nullable()->after('role')->constrained('custom_roles')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('custom_role_id');
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('custom_role_id');
        });

        Schema::dropIfExists('custom_roles');
    }
};
