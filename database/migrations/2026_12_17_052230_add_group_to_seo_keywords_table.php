<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keywords can be grouped (a product, a theme, the brand) so positions
     * are also reported per group.
     */
    public function up(): void
    {
        Schema::table('seo_keywords', function (Blueprint $table) {
            $table->string('group', 100)->nullable()->after('keyword');
            $table->index(['seo_project_id', 'group']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('seo_keywords', function (Blueprint $table) {
            $table->dropIndex(['seo_project_id', 'group']);
            $table->dropColumn('group');
        });
    }
};
