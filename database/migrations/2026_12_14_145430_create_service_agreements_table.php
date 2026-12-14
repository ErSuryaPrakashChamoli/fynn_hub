<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a client bought: a service and package for a period, its fee,
     * monthly commitments (deliverable kind and quantity), reporting,
     * service levels, revision policy, team, extra charges and exclusions.
     */
    public function up(): void
    {
        Schema::create('service_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->restrictOnDelete();
            $table->string('package_name', 150)->nullable();
            $table->string('status', 20);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->decimal('monthly_fee', 14, 2)->nullable();
            $table->char('currency', 3)->default('INR');
            $table->json('commitments')->nullable();
            $table->string('reporting_frequency', 20);
            $table->unsignedSmallInteger('response_hours')->nullable();
            $table->unsignedSmallInteger('turnaround_days')->nullable();
            $table->unsignedTinyInteger('revision_limit')->nullable();
            $table->json('team')->nullable();
            $table->json('additional_charges')->nullable();
            $table->text('exclusions')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('client_document_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'workspace_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_agreements');
    }
};
