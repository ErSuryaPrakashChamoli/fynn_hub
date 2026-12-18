<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A client's own LMS or website connection: one with a workspace serves
     * that client only, one without serves the organization's other
     * clients. At most one of each type per client and one for the
     * organization (`workspace_key` is 0 for the organization's, as a
     * unique key ignores nulls). A reconciliation run belongs to one LMS.
     */
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->foreignId('workspace_id')->nullable()->after('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('workspace_key')->virtualAs('COALESCE(workspace_id, 0)')->after('workspace_id');
        });

        Schema::table('integration_connections', function (Blueprint $table) {
            $table->unique(['organization_id', 'type', 'workspace_key'], 'integration_connections_owner_unique');
            $table->dropUnique(['organization_id', 'type']);
        });

        Schema::table('reconciliation_runs', function (Blueprint $table) {
            $table->foreignId('workspace_id')->nullable()->after('organization_id')->constrained()->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations. Stops, changing nothing, while a client has a
     * connection of its own: remove those first.
     */
    public function down(): void
    {
        if (DB::table('integration_connections')->whereNotNull('workspace_id')->exists()) {
            throw new RuntimeException('Remove the clients\' own connections before rolling this back.');
        }

        Schema::table('reconciliation_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workspace_id');
        });

        Schema::table('integration_connections', function (Blueprint $table) {
            $table->unique(['organization_id', 'type']);
            $table->dropUnique('integration_connections_owner_unique');
        });

        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropColumn('workspace_key');
        });

        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workspace_id');
        });
    }
};
