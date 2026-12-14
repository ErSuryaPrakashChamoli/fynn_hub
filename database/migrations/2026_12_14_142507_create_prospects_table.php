<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An agency's prospective clients (its own sales pipeline), kept apart
     * from leads, which are its clients' customers. A won prospect becomes
     * a client workspace.
     */
    public function up(): void
    {
        Schema::create('prospects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('company_name');
            $table->string('contact_name', 150)->nullable();
            $table->string('contact_designation', 100)->nullable();
            $table->text('contact_email')->nullable();
            $table->text('contact_phone')->nullable();
            $table->string('industry', 100)->nullable();
            $table->string('website_url')->nullable();
            $table->string('source', 30);
            $table->string('stage', 20);
            $table->decimal('estimated_monthly_value', 14, 2)->nullable();
            $table->json('services_of_interest')->nullable();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('next_follow_up_at')->nullable();
            $table->date('expected_close_on')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('stage_changed_at')->nullable();
            $table->string('lost_reason', 30)->nullable();
            $table->string('lost_note', 500)->nullable();
            $table->timestamp('won_at')->nullable();
            $table->timestamp('lost_at')->nullable();
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'stage']);
            $table->index(['organization_id', 'next_follow_up_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prospects');
    }
};
