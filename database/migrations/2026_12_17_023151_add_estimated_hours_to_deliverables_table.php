<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hours a deliverable is expected to take, for workload planning. Empty
     * means the standard hours for its kind.
     */
    public function up(): void
    {
        Schema::table('deliverables', function (Blueprint $table) {
            $table->decimal('estimated_hours', 6, 2)->nullable()->after('due_on');
        });
    }

    public function down(): void
    {
        Schema::table('deliverables', function (Blueprint $table) {
            $table->dropColumn('estimated_hours');
        });
    }
};
