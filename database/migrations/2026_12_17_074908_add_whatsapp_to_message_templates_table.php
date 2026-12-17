<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a WhatsApp template was approved as: its language code, its
     * category (marketing or utility) and whether its variables are named
     * ({{first_name}}) or numbered ({{1}}).
     */
    public function up(): void
    {
        Schema::table('message_templates', function (Blueprint $table) {
            $table->string('whatsapp_language', 15)->nullable()->after('dlt_text');
            $table->string('whatsapp_category', 20)->nullable()->after('whatsapp_language');
            $table->string('whatsapp_parameters', 12)->nullable()->after('whatsapp_category');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('message_templates', function (Blueprint $table) {
            $table->dropColumn(['whatsapp_language', 'whatsapp_category', 'whatsapp_parameters']);
        });
    }
};
