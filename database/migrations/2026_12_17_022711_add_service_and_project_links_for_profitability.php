<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ties time, expenses and invoice lines to the service agreement or the
     * project they were for, so margins can be worked out per service and
     * per project. Every link is optional and nothing existing changes.
     */
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('deliverable_id')->constrained()->nullOnDelete();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('service_agreement_id')->nullable()->after('workspace_id')->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->after('service_agreement_id')->constrained()->nullOnDelete();
        });

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->foreignId('service_agreement_id')->nullable()->after('invoice_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_agreement_id');
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->dropConstrainedForeignId('service_agreement_id');
        });

        Schema::table('time_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
        });
    }
};
