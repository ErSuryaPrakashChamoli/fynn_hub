<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Messages sent by a workflow step: one per run and step.
     */
    public function up(): void
    {
        Schema::table('marketing_messages', function (Blueprint $table) {
            $table->foreignId('workflow_run_id')->nullable()->after('campaign_id')->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('workflow_step')->nullable()->after('workflow_run_id');

            $table->unique(['workflow_run_id', 'workflow_step']);
        });
    }

    /**
     * Drops the foreign key first: MySQL backs it with the unique index.
     */
    public function down(): void
    {
        Schema::table('marketing_messages', function (Blueprint $table) {
            $table->dropForeign(['workflow_run_id']);
            $table->dropUnique(['workflow_run_id', 'workflow_step']);
            $table->dropColumn(['workflow_run_id', 'workflow_step']);
        });
    }
};
