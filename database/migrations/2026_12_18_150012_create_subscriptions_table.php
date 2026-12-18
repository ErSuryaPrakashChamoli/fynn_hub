<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One subscription per organization: where it stands, what period is
     * paid for and what happens when that ends. The plan itself stays on
     * the organization. A period without an end is managed by the platform
     * and never lapses.
     *
     * Existing organizations keep working as they do: trials keep their end
     * date, every other plan becomes active without an end.
     */
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->index();
            $table->timestamp('status_since');
            $table->string('billing_interval', 10)->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->string('next_plan', 30)->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('last_reminder', 60)->nullable();
            $table->timestamps();
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('suspension_reason', 20)->nullable()->after('suspended_at');
        });

        DB::table('organizations')->where('status', 'suspended')->update(['suspension_reason' => 'platform']);

        DB::table('organizations')->orderBy('id')->each(function (object $organization): void {
            DB::table('subscriptions')->insert([
                'organization_id' => $organization->id,
                'status' => $organization->plan === 'trial' ? 'trialing' : 'active',
                'status_since' => $organization->created_at ?? now(),
                'cancel_at_period_end' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('suspension_reason');
        });

        Schema::dropIfExists('subscriptions');
    }
};
