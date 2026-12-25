<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-02 (P-14 / P-32): organization-level low-stock threshold, read only through PolicyResolver.
 * NULL = inherit the platform default (5.0000, the value previously hard-coded in InventoryStockQuery), so every
 * existing organization keeps today's threshold until it sets its own. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->decimal('inventory_low_stock_threshold', 19, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('inventory_low_stock_threshold');
        });
    }
};
