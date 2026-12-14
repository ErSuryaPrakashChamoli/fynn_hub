<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Retrofits tenant ownership onto the single-organization FynnHub schema.
 *
 * - Every tenant table gets `organization_id`. Business data requires it;
 *   logs, alerts, health checks and inbound messages may be platform-level
 *   (null, never visible to a tenant).
 * - Existing rows (all FynnEdge's) are moved into a default organization,
 *   created only when there is data to move. Nothing is deleted.
 * - Unique keys that express business identity become per-organization, so
 *   two customers can never share a contact, source code or product code.
 * - `users.role` is copied into memberships, then dropped.
 */
return new class extends Migration
{
    /**
     * Tables whose rows must belong to an organization.
     *
     * @var list<string>
     */
    private const array Required = [
        'lead_sources', 'loan_products', 'product_aliases', 'source_field_mappings',
        'meta_connections', 'meta_pages', 'meta_lead_forms', 'contacts', 'api_clients',
        'leads', 'lead_submissions', 'lead_attributions', 'lead_status_changes', 'lead_updates',
        'outbound_deliveries', 'lms_employees', 'lead_lms_states', 'lms_status_mappings', 'reconciliation_runs',
    ];

    /**
     * Tables that may hold platform-level rows (organization_id null).
     *
     * @var list<string>
     */
    private const array Optional = ['inbound_messages', 'http_call_logs', 'integration_health_checks', 'alerts', 'audit_logs'];

    /**
     * Global unique keys replaced by per-organization ones:
     * table => [old index name, new unique columns (after organization_id)].
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const array ScopedUniques = [
        'contacts' => ['contacts_mobile_hash_unique', ['mobile_hash']],
        'lead_sources' => ['lead_sources_code_unique', ['code']],
        'loan_products' => ['loan_products_code_unique', ['code']],
        'product_aliases' => ['product_aliases_alias_unique', ['alias']],
        'lms_employees' => ['lms_employees_lms_employee_id_unique', ['lms_employee_id']],
        'lms_status_mappings' => ['lms_status_mappings_field_lms_value_unique', ['field', 'lms_value']],
        'inbound_messages' => ['inbound_messages_channel_external_id_unique', ['channel', 'external_id']],
    ];

    public function up(): void
    {
        foreach ([...self::Required, ...self::Optional] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('organization_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            });
        }

        foreach (['lead_sources', 'api_clients', 'meta_pages', 'leads'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('workspace_id')->nullable()->after('organization_id')->constrained()->restrictOnDelete();
            });
        }

        $this->moveExistingDataToDefaultOrganization();

        foreach (self::Required as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->unsignedBigInteger('organization_id')->nullable(false)->change();
            });
        }

        Schema::table('leads', function (Blueprint $blueprint) {
            $blueprint->unsignedBigInteger('workspace_id')->nullable(false)->change();
            $blueprint->index(['organization_id', 'received_at']);
        });

        foreach (self::ScopedUniques as $table => [$oldIndex, $columns]) {
            Schema::table($table, function (Blueprint $blueprint) use ($oldIndex, $columns) {
                $blueprint->dropUnique($oldIndex);
                $blueprint->unique(['organization_id', ...$columns]);
            });
        }

        Schema::table('contacts', function (Blueprint $blueprint) {
            $blueprint->dropIndex('contacts_email_hash_index');
            $blueprint->index(['organization_id', 'email_hash']);
        });

        Schema::table('users', function (Blueprint $blueprint) {
            $blueprint->dropColumn('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $blueprint) {
            $blueprint->string('role', 30)->default('employee')->after('email');
        });

        foreach (DB::table('memberships')->orderBy('id')->get() as $membership) {
            DB::table('users')->where('id', $membership->user_id)->update(['role' => $membership->role === 'owner' ? 'admin' : $membership->role]);
        }

        // Foreign keys go first: MySQL may be using the composite indexes below to serve them.
        foreach (['lead_sources', 'api_clients', 'meta_pages', 'leads'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['workspace_id']);
            });
        }

        foreach ([...self::Required, ...self::Optional] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['organization_id']);
            });
        }

        Schema::table('contacts', function (Blueprint $blueprint) {
            $blueprint->dropIndex(['organization_id', 'email_hash']);
            $blueprint->index('email_hash');
        });

        foreach (self::ScopedUniques as $table => [$oldIndex, $columns]) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                $blueprint->dropUnique(['organization_id', ...$columns]);
                $blueprint->unique($columns);
            });
        }

        Schema::table('leads', function (Blueprint $blueprint) {
            $blueprint->dropIndex(['organization_id', 'received_at']);
        });

        foreach (['lead_sources', 'api_clients', 'meta_pages', 'leads'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('workspace_id');
            });
        }

        foreach ([...self::Required, ...self::Optional] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('organization_id');
            });
        }
    }

    /**
     * Create the default organization when the database already holds data,
     * and assign every existing row and user to it.
     */
    private function moveExistingDataToDefaultOrganization(): void
    {
        $hasData = DB::table('users')->exists()
            || collect(self::Required)->contains(fn (string $table): bool => DB::table($table)->exists());

        if (! $hasData) {
            return;
        }

        $now = now();
        $name = (string) config('fynnhub.default_organization.name', 'FynnEdge');

        $organizationId = DB::table('organizations')->insertGetId([
            'name' => $name,
            'slug' => (string) config('fynnhub.default_organization.slug', Str::slug($name)),
            'operating_mode' => 'business',
            'status' => 'active',
            'plan' => 'enterprise',
            'timezone' => 'Asia/Kolkata',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $workspaceId = DB::table('workspaces')->insertGetId([
            'organization_id' => $organizationId,
            'name' => $name,
            'slug' => 'main',
            'status' => 'active',
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([...self::Required, ...self::Optional] as $table) {
            DB::table($table)->whereNull('organization_id')->update(['organization_id' => $organizationId]);
        }

        DB::table('leads')->whereNull('workspace_id')->update(['workspace_id' => $workspaceId]);

        foreach (DB::table('users')->orderBy('id')->get(['id', 'role', 'created_at']) as $user) {
            DB::table('memberships')->insert([
                'organization_id' => $organizationId,
                'user_id' => $user->id,
                'role' => $user->role === 'admin' ? 'owner' : $user->role,
                'workspace_access' => 'all',
                'is_active' => true,
                'joined_at' => $user->created_at ?? $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($user->role === 'admin') {
                DB::table('users')->where('id', $user->id)->update(['is_platform_admin' => true]);
            }
        }
    }
};
