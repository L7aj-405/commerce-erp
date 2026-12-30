<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-05 T01 (R-10..R-15): goods-receipt headers (BR-000001) with accepted / quarantine / rejected quantities per line,
 * approved substitutions, links from per-line receipts and condition rows to the GRN line, and the effective date of a
 * stock movement.
 *
 * - goods_receipts: draft → posted | reversed (live-only; sandbox keeps the per-line receipts of PUR-02/03).
 * - goods_receipt_lines: ordered (PO line) vs received variant; a different variant needs an approved purchase_substitution.
 * - purchase_substitutions: never change the purchase-order line (Q-05-4).
 * - procurement_receipts.goods_receipt_line_id, inventory_condition_movements.goods_receipt_line_id: nullable (legacy rows
 *   have no header, "Réception historique"); inventory_condition_movements.kind also takes reversed | returned.
 * - inventory_movements.occurred_at: nullable effective date (NULL ⇒ created_at), R-15. Movements stay immutable.
 *
 * Every tenant reference is a composite (organization_id, id) RESTRICT foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipt_sequences', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->primary();
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();
            $table->foreign('organization_id', 'grn_seq_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('receipt_number', 32);
            $table->string('status', 16)->default('draft'); // draft | posted | reversed
            $table->date('received_on');
            $table->string('supplier_delivery_reference', 255)->nullable();
            $table->text('notes')->nullable();
            $table->string('client_operation_id', 64)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by_user_id')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedBigInteger('reversed_by_user_id')->nullable();
            $table->string('reversal_reason', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'grn_org_id_unique');
            $table->unique(['organization_id', 'receipt_number'], 'grn_number_unique');
            $table->unique(['organization_id', 'client_operation_id'], 'grn_operation_unique');
            $table->index(['organization_id', 'purchase_order_id', 'status'], 'grn_po_status_idx');
            $table->index(['organization_id', 'store_id', 'received_on'], 'grn_store_date_idx');
            $table->foreign('organization_id', 'grn_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'store_id'], 'grn_store_fk')->references(['organization_id', 'id'])->on('stores')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_id'], 'grn_po_fk')->references(['organization_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_id'], 'grn_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['organization_id', 'warehouse_id'], 'grn_wh_fk')->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
            $table->foreign('created_by_user_id', 'grn_created_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('posted_by_user_id', 'grn_posted_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reversed_by_user_id', 'grn_reversed_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('purchase_substitutions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('purchase_order_line_id');
            $table->unsignedBigInteger('substitute_variant_id');
            $table->decimal('quantity', 19, 4);
            $table->string('reason', 1000);
            $table->string('status', 16)->default('requested'); // requested | approved | rejected
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'psub_org_id_unique');
            $table->index(['organization_id', 'purchase_order_line_id', 'status'], 'psub_line_status_idx');
            $table->foreign('organization_id', 'psub_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'purchase_order_id'], 'psub_po_fk')->references(['organization_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_line_id'], 'psub_po_line_fk')->references(['organization_id', 'id'])->on('purchase_order_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'substitute_variant_id'], 'psub_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign('requested_by_user_id', 'psub_requested_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('decided_by_user_id', 'psub_decided_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedInteger('position')->default(1);
            $table->unsignedBigInteger('purchase_order_line_id');
            $table->unsignedBigInteger('ordered_variant_id');
            $table->unsignedBigInteger('received_variant_id');
            $table->unsignedBigInteger('purchase_substitution_id')->nullable();
            $table->decimal('accepted_quantity', 19, 4)->default(0);
            $table->decimal('quarantine_quantity', 19, 4)->default(0);
            $table->decimal('rejected_quantity', 19, 4)->default(0);
            $table->string('rejection_reason', 1000)->nullable();
            $table->string('note', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'grnl_org_id_unique');
            $table->unique(['organization_id', 'goods_receipt_id', 'purchase_order_line_id', 'received_variant_id'], 'grnl_line_variant_unique');
            $table->index(['organization_id', 'purchase_order_line_id'], 'grnl_po_line_idx');
            $table->foreign('organization_id', 'grnl_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'goods_receipt_id'], 'grnl_grn_fk')->references(['organization_id', 'id'])->on('goods_receipts')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_line_id'], 'grnl_po_line_fk')->references(['organization_id', 'id'])->on('purchase_order_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'ordered_variant_id'], 'grnl_ordered_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign(['organization_id', 'received_variant_id'], 'grnl_received_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_substitution_id'], 'grnl_substitution_fk')->references(['organization_id', 'id'])->on('purchase_substitutions')->restrictOnDelete();
        });

        Schema::table('procurement_receipts', function (Blueprint $table) {
            $table->unsignedBigInteger('goods_receipt_line_id')->nullable();
            $table->index(['organization_id', 'goods_receipt_line_id'], 'proc_rcpt_grn_line_idx');
            $table->foreign(['organization_id', 'goods_receipt_line_id'], 'proc_rcpt_grn_line_fk')
                ->references(['organization_id', 'id'])->on('goods_receipt_lines')->restrictOnDelete();
        });
        if (Schema::hasTable('sandbox_procurement_receipts')) {
            Schema::table('sandbox_procurement_receipts', fn (Blueprint $table) => $table->unsignedBigInteger('goods_receipt_line_id')->nullable());
        }

        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('goods_receipt_line_id')->nullable();
            $table->unique(['organization_id', 'goods_receipt_line_id', 'kind', 'operation_key'], 'icm_grn_line_kind_operation_unique');
            $table->foreign(['organization_id', 'goods_receipt_line_id'], 'icm_grn_line_fk')
                ->references(['organization_id', 'id'])->on('goods_receipt_lines')->restrictOnDelete();
        });

        Schema::table('inventory_movements', fn (Blueprint $table) => $table->date('occurred_at')->nullable());
        if (Schema::hasTable('sandbox_inventory_movements')) {
            Schema::table('sandbox_inventory_movements', fn (Blueprint $table) => $table->date('occurred_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sandbox_inventory_movements') && Schema::hasColumn('sandbox_inventory_movements', 'occurred_at')) {
            Schema::table('sandbox_inventory_movements', fn (Blueprint $table) => $table->dropColumn('occurred_at'));
        }
        Schema::table('inventory_movements', fn (Blueprint $table) => $table->dropColumn('occurred_at'));
        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->dropForeign('icm_grn_line_fk');
            $table->dropUnique('icm_grn_line_kind_operation_unique');
            $table->dropColumn('goods_receipt_line_id');
        });
        if (Schema::hasTable('sandbox_procurement_receipts') && Schema::hasColumn('sandbox_procurement_receipts', 'goods_receipt_line_id')) {
            Schema::table('sandbox_procurement_receipts', fn (Blueprint $table) => $table->dropColumn('goods_receipt_line_id'));
        }
        Schema::table('procurement_receipts', function (Blueprint $table) {
            $table->dropForeign('proc_rcpt_grn_line_fk');
            $table->dropIndex('proc_rcpt_grn_line_idx');
            $table->dropColumn('goods_receipt_line_id');
        });
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('purchase_substitutions');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('goods_receipt_sequences');
    }
};
