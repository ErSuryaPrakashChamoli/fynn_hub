<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The ad click and analytics identifiers that came with a submission
     * (gclid, gbraid, wbraid, fbclid, fbc, fbp, ga_client_id), so a lead's
     * later progress can be reported to the platform that brought it.
     */
    public function up(): void
    {
        Schema::table('lead_attributions', function (Blueprint $table) {
            $table->json('click_ids')->nullable()->after('is_organic');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('lead_attributions', function (Blueprint $table) {
            $table->dropColumn('click_ids');
        });
    }
};
