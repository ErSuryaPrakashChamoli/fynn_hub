<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What an hour of a member's time costs the organization, and how many
     * hours a week they can give. Both empty until set.
     */
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->decimal('hourly_cost', 10, 2)->nullable()->after('is_active');
            $table->decimal('weekly_capacity_hours', 5, 2)->nullable()->after('hourly_cost');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn(['hourly_cost', 'weekly_capacity_hours']);
        });
    }
};
