<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where an approved reply can be posted from FLI: set only on comments
     * read from Facebook or Instagram that the platform lets the Page or
     * account answer.
     */
    public function up(): void
    {
        Schema::table('reputation_items', function (Blueprint $table) {
            $table->string('reply_target', 30)->nullable()->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('reputation_items', function (Blueprint $table) {
            $table->dropColumn('reply_target');
        });
    }
};
