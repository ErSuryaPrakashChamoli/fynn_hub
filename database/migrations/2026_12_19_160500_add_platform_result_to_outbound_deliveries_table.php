<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What an ad platform made of a conversion after taking it, and when to
     * ask next. Google does not say how long its request IDs are, so there
     * is room for longer ones.
     */
    public function up(): void
    {
        Schema::table('outbound_deliveries', function (Blueprint $table) {
            $table->string('remote_id', 191)->nullable()->change();
            $table->string('result', 20)->nullable()->after('response_body');
            $table->text('result_detail')->nullable()->after('result');
            $table->unsignedSmallInteger('result_checks')->default(0)->after('result_detail');
            $table->timestamp('result_check_at')->nullable()->after('result_checks');
            $table->timestamp('result_at')->nullable()->after('result_check_at');

            $table->index('result_check_at');
        });
    }

    /**
     * `remote_id` stays wider: narrowing it could cut off IDs already kept.
     */
    public function down(): void
    {
        Schema::table('outbound_deliveries', function (Blueprint $table) {
            $table->dropIndex(['result_check_at']);
            $table->dropColumn(['result', 'result_detail', 'result_checks', 'result_check_at', 'result_at']);
        });
    }
};
