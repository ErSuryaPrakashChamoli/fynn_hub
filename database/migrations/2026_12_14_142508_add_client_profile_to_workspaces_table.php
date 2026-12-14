<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Client profile details on the workspace (an agency's client or a
     * business's brand): legal identity, billing, the account manager and
     * onboarding progress. All nullable, so existing workspaces are unchanged.
     */
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->string('legal_name')->nullable()->after('name');
            $table->string('tax_id', 30)->nullable()->after('legal_name');
            $table->text('billing_address')->nullable()->after('tax_id');
            $table->foreignId('account_manager_user_id')->nullable()->after('website_url')->constrained('users')->nullOnDelete();
            $table->date('client_since')->nullable()->after('account_manager_user_id');
            $table->timestamp('onboarding_completed_at')->nullable()->after('client_since');
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_manager_user_id');
            $table->dropColumn(['legal_name', 'tax_id', 'billing_address', 'client_since', 'onboarding_completed_at']);
        });
    }
};
