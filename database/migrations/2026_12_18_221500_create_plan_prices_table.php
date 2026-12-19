<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a plan costs a month or a year, before tax. A plan without a
     * price is not sold online.
     */
    public function up(): void
    {
        Schema::create('plan_prices', function (Blueprint $table) {
            $table->id();
            $table->string('plan', 30);
            $table->string('billing_interval', 10);
            $table->char('currency', 3);
            $table->decimal('amount', 14, 2);
            $table->timestamps();

            $table->unique(['plan', 'billing_interval']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('plan_prices');
    }
};
