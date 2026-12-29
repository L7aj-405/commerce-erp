<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-03 T01 (P-02): one purchasing model with three demand types on the purchase-order line.
 *
 * - purchase_order_lines.demand_type: 'sales_order' (default: every existing row, no data rewrite) | 'stock' | 'new_product'.
 *   The three sales-order links become nullable; actions enforce demand_type = sales_order <=> all three links set.
 *   Commercial terms per line: discount_rate, tax_rate, line_total_ht, supplier_sku. The link to a purchase request is held
 *   by purchase_request_lines.purchase_order_line_id only (one direction, no FK cycle).
 * - procurement_receipts: the requirement and reservation links become nullable (a stock receipt reserves nothing);
 *   demand_type is copied from the line.
 * - purchase_orders: header totals (NULL while any line is unpriced) and the approval trail; status gains 'pending_approval'
 *   (varchar, no schema change needed).
 *
 * MySQL refuses to change the nullability of a column used by a foreign key, so each affected key is dropped and re-created
 * with the same definition. Sandbox mirror tables get the same changes.
 *
 * down() is refused once a non-sales line or a reservation-less receipt exists: the links could not become NOT NULL again.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([false, true] as $sandbox) {
            $this->purchaseOrderLines($sandbox);
            $this->procurementReceipts($sandbox);
            $this->purchaseOrders($sandbox);
        }
    }

    public function down(): void
    {
        foreach (['purchase_order_lines', 'sandbox_purchase_order_lines'] as $table) {
            if (DB::table($table)->where('demand_type', '!=', 'sales_order')->exists()) {
                throw new RuntimeException("{$table} holds stock / new-product lines: PUR-03 T01 cannot be rolled back.");
            }
        }
        foreach (['procurement_receipts', 'sandbox_procurement_receipts'] as $table) {
            if (DB::table($table)->whereNull('sales_order_procurement_id')->orWhereNull('inventory_reservation_id')->exists()) {
                throw new RuntimeException("{$table} holds receipts without a requirement or reservation: PUR-03 T01 cannot be rolled back.");
            }
        }

        foreach ([true, false] as $sandbox) {
            $prefix = $sandbox ? 'sandbox_' : '';
            Schema::table($prefix.'purchase_orders', fn (Blueprint $table) => $table->dropColumn([
                'subtotal_ht', 'discount_total', 'freight_ht', 'tax_total', 'total_ttc',
                'submitted_at', 'submitted_by_user_id', 'approved_at', 'approved_by_user_id', 'rejected_at', 'rejected_by_user_id', 'rejection_reason',
            ]));
            Schema::table($prefix.'procurement_receipts', fn (Blueprint $table) => $table->dropColumn('demand_type'));
            Schema::table($prefix.'purchase_order_lines', function (Blueprint $table) {
                $table->dropColumn(['demand_type', 'discount_rate', 'tax_rate', 'line_total_ht', 'supplier_sku']);
            });
            $this->relinkLines($sandbox, nullable: false);
            $this->relinkReceipts($sandbox, nullable: false);
        }
    }

    private function purchaseOrderLines(bool $sandbox): void
    {
        $this->relinkLines($sandbox, nullable: true);
        Schema::table(($sandbox ? 'sandbox_' : '').'purchase_order_lines', function (Blueprint $table) {
            $table->string('demand_type', 16)->default('sales_order')->after('purchase_order_id');
            $table->decimal('discount_rate', 9, 4)->default(0)->after('unit_price');
            $table->decimal('tax_rate', 9, 4)->nullable()->after('discount_rate');
            $table->decimal('line_total_ht', 19, 4)->nullable()->after('tax_rate');
            $table->string('supplier_sku', 100)->nullable()->after('product_variant_id');
        });
    }

    private function procurementReceipts(bool $sandbox): void
    {
        $this->relinkReceipts($sandbox, nullable: true);
        Schema::table(($sandbox ? 'sandbox_' : '').'procurement_receipts', function (Blueprint $table) {
            $table->string('demand_type', 16)->default('sales_order')->after('purchase_order_line_id');
        });
    }

    private function purchaseOrders(bool $sandbox): void
    {
        $prefix = $sandbox ? 'sbx_po' : 'po';
        Schema::table(($sandbox ? 'sandbox_' : '').'purchase_orders', function (Blueprint $table) use ($prefix) {
            $table->decimal('subtotal_ht', 19, 4)->nullable()->after('currency_code');
            $table->decimal('discount_total', 19, 4)->nullable()->after('subtotal_ht');
            $table->decimal('freight_ht', 19, 4)->default(0)->after('discount_total');
            $table->decimal('tax_total', 19, 4)->nullable()->after('freight_ht');
            $table->decimal('total_ttc', 19, 4)->nullable()->after('tax_total');
            $table->timestamp('submitted_at')->nullable()->after('ordered_at');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable()->after('submitted_at');
            $table->timestamp('approved_at')->nullable()->after('submitted_by_user_id');
            $table->unsignedBigInteger('approved_by_user_id')->nullable()->after('approved_at');
            $table->timestamp('rejected_at')->nullable()->after('approved_by_user_id');
            $table->unsignedBigInteger('rejected_by_user_id')->nullable()->after('rejected_at');
            $table->string('rejection_reason', 1000)->nullable()->after('rejected_by_user_id');

            $table->foreign('submitted_by_user_id', "{$prefix}_submitted_by_fk")->references('id')->on('users')->nullOnDelete();
            $table->foreign('approved_by_user_id', "{$prefix}_approved_by_fk")->references('id')->on('users')->nullOnDelete();
            $table->foreign('rejected_by_user_id', "{$prefix}_rejected_by_fk")->references('id')->on('users')->nullOnDelete();
        });
    }

    /** Drops and re-creates the sales links of purchase-order lines around a nullability change. */
    private function relinkLines(bool $sandbox, bool $nullable): void
    {
        $table = ($sandbox ? 'sandbox_' : '').'purchase_order_lines';
        $keys = $sandbox
            ? ['sbx_pol_proc_fk' => [['sandbox_id', 'sales_order_procurement_id'], ['sandbox_id', 'id'], 'sandbox_sales_order_procurements'],
                'sbx_pol_so_fk' => [['organization_id', 'sales_order_id'], ['organization_id', 'id'], 'sales_orders'],
                'sbx_pol_sol_fk' => [['organization_id', 'sales_order_line_id'], ['organization_id', 'id'], 'sales_order_lines']]
            : ['pol_procurement_fk' => [['organization_id', 'sales_order_procurement_id'], ['organization_id', 'id'], 'sales_order_procurements'],
                'pol_sales_order_fk' => [['organization_id', 'sales_order_id'], ['organization_id', 'id'], 'sales_orders'],
                'pol_sales_line_fk' => [['organization_id', 'sales_order_line_id'], ['organization_id', 'id'], 'sales_order_lines']];
        $this->relink($table, $keys, ['sales_order_procurement_id', 'sales_order_id', 'sales_order_line_id'], $nullable);
    }

    /** Drops and re-creates the requirement / reservation links of receipts around a nullability change. */
    private function relinkReceipts(bool $sandbox, bool $nullable): void
    {
        $table = ($sandbox ? 'sandbox_' : '').'procurement_receipts';
        $keys = $sandbox
            ? ['sbx_rcpt_proc_fk' => [['sandbox_id', 'sales_order_procurement_id'], ['sandbox_id', 'id'], 'sandbox_sales_order_procurements'],
                'sbx_rcpt_res_fk' => [['sandbox_id', 'inventory_reservation_id'], ['sandbox_id', 'id'], 'sandbox_inventory_reservations']]
            : ['proc_rcpt_procurement_fk' => [['organization_id', 'sales_order_procurement_id'], ['organization_id', 'id'], 'sales_order_procurements']];
        $this->relink($table, $keys, ['sales_order_procurement_id', 'inventory_reservation_id'], $nullable);
    }

    /** @param  array<string, array{0: list<string>, 1: list<string>, 2: string}>  $keys */
    private function relink(string $table, array $keys, array $columns, bool $nullable): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $nullable) {
                foreach ($columns as $column) {
                    $blueprint->unsignedBigInteger($column)->nullable($nullable)->change();
                }
            });

            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($keys) {
            foreach (array_keys($keys) as $name) {
                $blueprint->dropForeign($name);
            }
        });

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $nullable) {
            foreach ($columns as $column) {
                $blueprint->unsignedBigInteger($column)->nullable($nullable)->change();
            }
        });

        Schema::table($table, function (Blueprint $blueprint) use ($keys) {
            foreach ($keys as $name => [$local, $remote, $on]) {
                $blueprint->foreign($local, $name)->references($remote)->on($on)->restrictOnDelete();
            }
        });
    }
};
