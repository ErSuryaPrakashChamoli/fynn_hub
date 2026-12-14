<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The result of each spreadsheet row. One row per row number, so an
     * interrupted import resumes where it stopped. A failed row keeps its
     * values (encrypted) so it can be downloaded, corrected and re-uploaded.
     */
    public function up(): void
    {
        Schema::create('lead_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('lead_import_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('status', 20);
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->json('errors')->nullable();
            $table->longText('values')->nullable();
            $table->timestamps();

            $table->unique(['lead_import_id', 'row_number']);
            $table->index(['lead_import_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_import_rows');
    }
};
