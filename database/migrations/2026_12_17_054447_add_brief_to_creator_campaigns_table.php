<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The campaign's brief for its creators: the text, the disclosure each
     * post must carry, a version raised on every change, and who approved
     * which version.
     */
    public function up(): void
    {
        Schema::table('creator_campaigns', function (Blueprint $table) {
            $table->text('brief')->nullable()->after('landing_url');
            $table->string('brief_disclosure', 200)->nullable()->after('brief');
            $table->string('brief_status', 20)->nullable()->after('brief_disclosure');
            $table->unsignedInteger('brief_version')->default(0)->after('brief_status');
            $table->foreignId('brief_approved_by_user_id')->nullable()->after('brief_version')->constrained('users')->nullOnDelete();
            $table->timestamp('brief_approved_at')->nullable()->after('brief_approved_by_user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('creator_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('brief_approved_by_user_id');
            $table->dropColumn(['brief', 'brief_disclosure', 'brief_status', 'brief_version', 'brief_approved_at']);
        });
    }
};
