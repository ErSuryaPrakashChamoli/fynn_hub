<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Online payments for subscriptions, one row per payment page opened
     * with the provider. `price` and `credit` are before tax, `amount` is
     * what is charged. The unique provider references keep one payment from
     * ever counting twice.
     *
     * A subscription also keeps when a smaller plan that is already paid for
     * begins, and the client of the selling organization that the customer
     * is invoiced as.
     */
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('reference')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('purpose', 20);
            $table->string('plan', 30);
            $table->string('billing_interval', 10);
            $table->char('currency', 3);
            $table->decimal('price', 14, 2);
            $table->decimal('credit', 14, 2)->default(0);
            $table->decimal('tax', 14, 2)->default(0);
            $table->decimal('amount', 14, 2);
            $table->json('buyer');
            $table->timestamp('replaces_until')->nullable();
            $table->string('status', 20);
            $table->string('problem', 500)->nullable();
            $table->string('provider', 30);
            $table->string('provider_checkout_id', 100)->nullable();
            $table->string('checkout_url', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('provider_payment_id', 100)->nullable();
            $table->string('method', 30)->nullable();
            $table->decimal('received_amount', 14, 2)->nullable();
            $table->decimal('refunded_amount', 14, 2)->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['provider', 'provider_checkout_id']);
            $table->unique(['provider', 'provider_payment_id']);
            $table->index(['organization_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('next_plan_at')->nullable()->after('next_plan');
            $table->foreignId('billing_workspace_id')->nullable()->after('last_reminder')->constrained('workspaces')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('billing_workspace_id');
            $table->dropColumn('next_plan_at');
        });

        Schema::dropIfExists('subscription_payments');
    }
};
