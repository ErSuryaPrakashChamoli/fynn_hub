<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a media probe found in a clean video or audio file: duration and
     * codec, checked against each platform's limits before publishing.
     */
    public function up(): void
    {
        Schema::table('asset_versions', function (Blueprint $table) {
            $table->unsignedInteger('duration_ms')->nullable()->after('height');
            $table->string('codec', 40)->nullable()->after('duration_ms');
            $table->timestamp('probed_at')->nullable()->after('codec');
        });
    }

    public function down(): void
    {
        Schema::table('asset_versions', function (Blueprint $table) {
            $table->dropColumn(['duration_ms', 'codec', 'probed_at']);
        });
    }
};
