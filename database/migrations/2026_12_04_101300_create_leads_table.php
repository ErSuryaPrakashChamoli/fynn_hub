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
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->ulid('central_lead_id')->unique();
            $table->string('reference', 20)->unique();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->foreignId('lead_source_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 30)->index();
            $table->string('customer_name')->nullable();
            $table->string('product_name')->nullable();
            $table->decimal('requested_amount', 15, 2)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('pincode', 10)->nullable();
            $table->string('employment_type', 40)->nullable();
            $table->decimal('monthly_income', 15, 2)->nullable();
            $table->string('company_name')->nullable();
            $table->string('business_name')->nullable();
            $table->json('extra')->nullable();
            $table->string('external_source_id', 191)->nullable();
            $table->string('website_lead_id', 191)->nullable()->index();
            $table->string('meta_lead_id', 50)->nullable()->index();
            $table->string('lms_record_type', 50)->nullable();
            $table->string('lms_record_id', 64)->nullable()->index();
            $table->string('distribution_status', 30)->default('pending')->index();
            $table->string('distribution_reason')->nullable();
            $table->timestamp('lms_accepted_at')->nullable();
            $table->string('lms_milestone', 30)->nullable()->index();
            $table->string('lms_outcome', 30)->nullable()->index();
            $table->string('lms_status_label')->nullable();
            $table->timestamp('lms_synced_at')->nullable();
            $table->unsignedInteger('submissions_count')->default(1);
            $table->timestamp('source_created_at')->nullable();
            $table->timestamp('received_at')->index();
            $table->timestamp('last_submission_at')->nullable();
            $table->timestamps();
            $table->index(['lead_source_id', 'received_at']);
            $table->index(['loan_product_id', 'received_at']);
            $table->index(['contact_id', 'loan_product_id', 'received_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
