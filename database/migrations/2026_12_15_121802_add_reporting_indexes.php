<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indexes for the lists, reports and "data as of" times that read one
     * organization's rows by date or status. Without them MySQL reads every
     * row of the organization (measured on a year of 262,000 leads: the
     * deliveries list took a second, the latest LMS sync 0.7 seconds).
     * Adding an index does not lock the table on MySQL 8.
     *
     * @var array<string, list<list<string>>>
     */
    private const array Indexes = [
        'leads' => [['organization_id', 'lms_synced_at']],
        'outbound_deliveries' => [
            ['organization_id', 'created_at'],
            ['organization_id', 'status', 'created_at'],
            ['organization_id', 'updated_at'],
        ],
        'lead_status_changes' => [['organization_id', 'kind', 'occurred_at']],
        'distribution_decisions' => [['organization_id', 'decided_at']],
        'marketing_messages' => [
            ['organization_id', 'created_at'],
            ['organization_id', 'sent_at'],
        ],
    ];

    public function up(): void
    {
        foreach (self::Indexes as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach ($indexes as $columns) {
                    $blueprint->index($columns);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::Indexes as $table => $indexes) {
            $keepsOne = $this->keepsAnOrganizationIndex($table, $indexes);

            Schema::table($table, function (Blueprint $blueprint) use ($table, $indexes, $keepsOne) {
                if (! $keepsOne) {
                    $blueprint->index('organization_id', "{$table}_organization_id_foreign");
                }

                foreach ($indexes as $columns) {
                    $blueprint->dropIndex($columns);
                }
            });
        }
    }

    /**
     * MySQL drops the index it made for the organization foreign key once
     * another index starts with organization_id, and refuses to drop the
     * last such index while the key needs one. So that plain index is put
     * back first when none of the table's other indexes would serve the key.
     *
     * @param  list<list<string>>  $dropping
     */
    private function keepsAnOrganizationIndex(string $table, array $dropping): bool
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return true;
        }

        $names = array_map(fn (array $columns): string => strtolower($table.'_'.implode('_', $columns).'_index'), $dropping);

        foreach (Schema::getIndexes($table) as $index) {
            if (($index['columns'][0] ?? null) === 'organization_id' && ! in_array(strtolower($index['name']), $names, true)) {
                return true;
            }
        }

        return false;
    }
};
