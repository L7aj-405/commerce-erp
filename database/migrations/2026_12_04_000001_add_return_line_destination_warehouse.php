<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FC-03.3-R / FC033-D03: the reception warehouse is decided per returned line.
 *
 * - customer_return_lines.warehouse_id (new, nullable): destination of a stock line; NULL for a non-stock item and for
 *   rows written before this migration, which keep using the header warehouse.
 * - customer_returns.warehouse_id becomes nullable: NULL when the lines go to several warehouses or none is stocked.
 *
 * Additive and backward compatible: no existing row is modified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_returns', function (Blueprint $table) {
            $table->unsignedBigInteger('warehouse_id')->nullable()->change();
        });
        Schema::table('customer_return_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->foreign(['organization_id', 'warehouse_id'], 'cust_return_line_warehouse_fk')
                ->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Rolling back would lose the destination of returns that only exist in the new form.
        if (DB::table('customer_returns')->whereNull('warehouse_id')->exists()
            || DB::table('customer_return_lines as l')->join('customer_returns as r', 'r.id', '=', 'l.customer_return_id')
                ->whereNotNull('l.warehouse_id')->whereColumn('l.warehouse_id', '!=', 'r.warehouse_id')->exists()) {
            throw new RuntimeException('Cannot remove return line destinations while returns depend on them.');
        }

        Schema::table('customer_return_lines', function (Blueprint $table) {
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite' ? ['organization_id', 'warehouse_id'] : 'cust_return_line_warehouse_fk');
            $table->dropColumn('warehouse_id');
        });
        Schema::table('customer_returns', function (Blueprint $table) {
            $table->unsignedBigInteger('warehouse_id')->nullable(false)->change();
        });
    }
};
