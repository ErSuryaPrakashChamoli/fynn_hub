<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An SMS template's DLT registration: the header it is registered with
     * (its DLT template ID stays in `provider_template`) and the text
     * exactly as registered, with its tagged variables.
     */
    public function up(): void
    {
        Schema::table('message_templates', function (Blueprint $table) {
            $table->foreignId('sms_header_id')->nullable()->after('provider_template')->constrained()->restrictOnDelete();
            $table->text('dlt_text')->nullable()->after('sms_header_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('message_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sms_header_id');
            $table->dropColumn('dlt_text');
        });
    }
};
