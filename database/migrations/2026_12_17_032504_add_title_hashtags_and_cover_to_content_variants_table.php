<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An account's variant can have its own title (YouTube, Pinterest,
     * TikTok photos), hashtags added to the copy, and a cover image for a
     * video.
     */
    public function up(): void
    {
        Schema::table('content_variants', function (Blueprint $table) {
            $table->string('title', 200)->nullable()->after('body');
            $table->json('hashtags')->nullable()->after('title');
            $table->foreignId('cover_asset_id')->nullable()->after('asset_ids')->constrained('assets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('content_variants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cover_asset_id');
            $table->dropColumn(['title', 'hashtags']);
        });
    }
};
