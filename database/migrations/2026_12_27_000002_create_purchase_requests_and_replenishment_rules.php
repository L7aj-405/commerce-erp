<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-03 T01 (R-03..R-05, D-A4, D-A7): non-sales purchase demand and replenishment.
 *
 * - purchase_request_sequences (DA-000001), purchase_requests / purchase_request_lines: manual, reorder-proposal and out-of-stock demand that a buyer converts into
 *   purchase-order lines (demand_type stock / new_product). Live-only, like supplier invoices.
 * - inventory_replenishment_rules: min / max per (warehouse, variant) (Q-03-2, approved 2026-12-26).
 * - organizations.purchase_approval_threshold: NULL = no approval (D-A4); applies to every purchase order (Q-03-1).
 * - organizations.supplier_invoices_enabled: NULL = follow the SUPPLIER_INVOICES_ENABLED env flag (D-A7).
 *
 * Every tenant reference is a composite (organization_id, id) RESTRICT foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_request_sequences', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->primary();
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();
            $table->foreign('organization_id', 'preq_seq_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('store_id');
            $table->string('request_number', 32);
            $table->string('source', 16); // manual | reorder | out_of_stock
            $table->string('status', 16)->default('open'); // open | converted | cancelled
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'preq_org_id_unique');
            $table->unique(['organization_id', 'request_number'], 'preq_number_unique');
            $table->index(['organization_id', 'store_id', 'status'], 'preq_store_status_idx');
            $table->foreign('organization_id', 'preq_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'store_id'], 'preq_store_fk')->references(['organization_id', 'id'])->on('stores')->restrictOnDelete();
            $table->foreign('requested_by_user_id', 'preq_requested_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancelled_by_user_id', 'preq_cancelled_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('purchase_request_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('purchase_request_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->decimal('quantity', 19, 4);
            $table->unsignedBigInteger('suggested_supplier_id')->nullable();
            $table->unsignedBigInteger('replenishment_rule_id')->nullable();
            $table->unsignedBigInteger('purchase_order_line_id')->nullable(); // set on conversion (idempotency)
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'preql_org_id_unique');
            $table->unique(['organization_id', 'purchase_order_line_id'], 'preql_po_line_unique');
            $table->index(['organization_id', 'purchase_request_id'], 'preql_request_idx');
            $table->foreign('organization_id', 'preql_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'purchase_request_id'], 'preql_request_fk')->references(['organization_id', 'id'])->on('purchase_requests')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'preql_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign(['organization_id', 'warehouse_id'], 'preql_wh_fk')->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
            $table->foreign(['organization_id', 'suggested_supplier_id'], 'preql_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_line_id'], 'preql_po_line_fk')->references(['organization_id', 'id'])->on('purchase_order_lines')->restrictOnDelete();
        });

        Schema::create('inventory_replenishment_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('min_quantity', 19, 4);
            $table->decimal('max_quantity', 19, 4);
            $table->unsignedBigInteger('preferred_supplier_id')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'repl_org_id_unique');
            $table->unique(['organization_id', 'warehouse_id', 'product_variant_id'], 'repl_wh_variant_unique');
            $table->foreign('organization_id', 'repl_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'warehouse_id'], 'repl_wh_fk')->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'repl_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign(['organization_id', 'preferred_supplier_id'], 'repl_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign('updated_by_user_id', 'repl_updated_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('purchase_request_lines', function (Blueprint $table) {
            $table->foreign(['organization_id', 'replenishment_rule_id'], 'preql_rule_fk')
                ->references(['organization_id', 'id'])->on('inventory_replenishment_rules')->restrictOnDelete();
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->decimal('purchase_approval_threshold', 19, 4)->nullable();
            $table->boolean('supplier_invoices_enabled')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn(['purchase_approval_threshold', 'supplier_invoices_enabled']));
        Schema::table('purchase_request_lines', fn (Blueprint $table) => $table->dropForeign('preql_rule_fk'));
        Schema::dropIfExists('inventory_replenishment_rules');
        Schema::dropIfExists('purchase_request_lines');
        Schema::dropIfExists('purchase_requests');
        Schema::dropIfExists('purchase_request_sequences');
    }
};
