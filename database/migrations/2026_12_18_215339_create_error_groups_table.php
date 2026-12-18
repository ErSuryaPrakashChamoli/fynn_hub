<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Errors of the platform's own code, grouped by what went wrong and
     * where. They belong to the platform, not to an organization; the last
     * organization they happened in is kept to help find the cause.
     */
    public function up(): void
    {
        Schema::create('error_groups', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 64)->unique();
            $table->string('type');
            $table->string('message', 1000)->nullable();
            $table->string('location', 500);
            $table->text('trace')->nullable();
            $table->string('happened_in')->nullable();
            $table->foreignId('last_organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->unsignedBigInteger('occurrences')->default(0);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->timestamp('opened_at')->index();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_groups');
    }
};
