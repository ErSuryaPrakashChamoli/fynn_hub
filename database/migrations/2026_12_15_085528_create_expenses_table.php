<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Money spent for clients or on the organization itself, with the
     * receipt and, for billable expenses, the invoice line that charges
     * them on.
     */
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('category', 20);
            $table->string('description', 255);
            $table->string('vendor', 200)->nullable();
            $table->date('spent_on');
            $table->string('currency', 3);
            $table->decimal('amount', 14, 2);
            $table->decimal('tax_amount', 14, 2)->default(0);
            $table->boolean('billable')->default(false);
            $table->foreignId('invoice_line_id')->nullable()->constrained()->nullOnDelete();
            $table->string('receipt_disk', 50)->nullable();
            $table->string('receipt_path', 500)->nullable();
            $table->string('receipt_name', 255)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'spent_on']);
            $table->index(['organization_id', 'workspace_id', 'spent_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
