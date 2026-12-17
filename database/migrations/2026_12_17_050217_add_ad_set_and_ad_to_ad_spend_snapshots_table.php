<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Spend can be kept per ad set and ad, not only per campaign. Rows of a
     * whole campaign keep empty ad set and ad keys, so existing figures stay
     * as they are.
     */
    public function up(): void
    {
        Schema::table('ad_spend_snapshots', function (Blueprint $table) {
            $table->string('adset_key', 150)->default('')->after('campaign_name');
            $table->string('adset_name')->nullable()->after('adset_key');
            $table->string('ad_key', 150)->default('')->after('adset_name');
            $table->string('ad_name')->nullable()->after('ad_key');

            $table->unique(['ad_account_id', 'date', 'campaign_key', 'adset_key', 'ad_key'], 'ad_spend_snapshots_detail_unique');
            $table->index(['ad_account_id', 'campaign_key']);
        });

        Schema::table('ad_spend_snapshots', function (Blueprint $table) {
            $table->dropUnique(['ad_account_id', 'date', 'campaign_key']);
        });
    }

    /**
     * Ad set and ad rows are added up into one row per campaign and day
     * before the detail columns go, as imports did before.
     */
    public function down(): void
    {
        $groups = DB::table('ad_spend_snapshots')
            ->select('ad_account_id', 'date', 'campaign_key')
            ->groupBy('ad_account_id', 'date', 'campaign_key')
            ->havingRaw('count(*) > 1 or max(adset_key) <> \'\' or max(ad_key) <> \'\'')
            ->get();

        foreach ($groups as $group) {
            $rows = DB::table('ad_spend_snapshots')
                ->where('ad_account_id', $group->ad_account_id)
                ->where('date', $group->date)
                ->where('campaign_key', $group->campaign_key)
                ->orderBy('id')
                ->get();
            $keep = $rows->first();

            DB::table('ad_spend_snapshots')->where('id', $keep->id)->update([
                'spend' => round((float) $rows->sum('spend'), 2),
                'impressions' => (int) $rows->sum('impressions'),
                'clicks' => (int) $rows->sum('clicks'),
                'reported_leads' => (int) $rows->sum('reported_leads'),
                'adset_key' => '',
                'ad_key' => '',
            ]);
            DB::table('ad_spend_snapshots')->whereIn('id', $rows->pluck('id')->slice(1)->all())->delete();
        }

        Schema::table('ad_spend_snapshots', function (Blueprint $table) {
            $table->unique(['ad_account_id', 'date', 'campaign_key']);
        });

        Schema::table('ad_spend_snapshots', function (Blueprint $table) {
            $table->dropUnique('ad_spend_snapshots_detail_unique');
            $table->dropIndex(['ad_account_id', 'campaign_key']);
            $table->dropColumn(['adset_key', 'adset_name', 'ad_key', 'ad_name']);
        });
    }
};
