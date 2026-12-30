<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-07 T01 (R-17, D-C3): supplier returns (RF-000001) with lines from stock or supplier quarantine, supplier credit
 * notes (AVF-000001) mirroring supplier invoices, and credit allocations to finance obligations (payables reduced by
 * credit, never by editing an obligation). Live only. Composite (organization_id, id) RESTRICT foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['supplier_return_sequences' => 'srt_seq_org_fk', 'supplier_credit_note_sequences' => 'scn_seq_org_fk'] as $name => $fk) {
            Schema::create($name, function (Blueprint $table) use ($fk) {
                $table->unsignedBigInteger('organization_id')->primary();
                $table->unsignedBigInteger('next_number')->default(1);
                $table->timestamps();
                $table->foreign('organization_id', $fk)->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        Schema::create('supplier_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('return_number', 32);
            $table->string('status', 16)->default('draft'); // draft | shipped | cancelled
            $table->date('return_date');
            $table->string('reason', 1000);
            $table->string('carrier_reference', 255)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->unsignedBigInteger('shipped_by_user_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->unsignedInteger('row_version')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'srt_org_id_unique');
            $table->unique(['organization_id', 'return_number'], 'srt_number_unique');
            $table->index(['organization_id', 'supplier_id', 'status'], 'srt_supplier_status_idx');
            $table->index(['organization_id', 'purchase_order_id'], 'srt_po_idx');
            $table->foreign('organization_id', 'srt_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'store_id'], 'srt_store_fk')->references(['organization_id', 'id'])->on('stores')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_id'], 'srt_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_id'], 'srt_po_fk')->references(['organization_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->foreign(['organization_id', 'warehouse_id'], 'srt_wh_fk')->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
            $table->foreign('created_by_user_id', 'srt_created_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('shipped_by_user_id', 'srt_shipped_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancelled_by_user_id', 'srt_cancelled_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('supplier_return_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('supplier_return_id');
            $table->unsignedInteger('position');
            $table->unsignedBigInteger('purchase_order_line_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('source', 16); // stock | quarantine
            $table->unsignedBigInteger('goods_receipt_line_id')->nullable(); // required for quarantine
            $table->decimal('quantity', 19, 4);
            $table->string('resolution', 16)->default('credit'); // credit | replacement
            $table->decimal('credited_quantity', 19, 4)->default(0);
            $table->string('reason', 1000)->nullable();
            $table->unsignedBigInteger('inventory_movement_id')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'srtl_org_id_unique');
            $table->index(['organization_id', 'purchase_order_line_id'], 'srtl_po_line_idx');
            $table->foreign('organization_id', 'srtl_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'supplier_return_id'], 'srtl_return_fk')->references(['organization_id', 'id'])->on('supplier_returns')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_line_id'], 'srtl_po_line_fk')->references(['organization_id', 'id'])->on('purchase_order_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'srtl_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign(['organization_id', 'goods_receipt_line_id'], 'srtl_grn_line_fk')->references(['organization_id', 'id'])->on('goods_receipt_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'inventory_movement_id'], 'srtl_movement_fk')->references(['organization_id', 'id'])->on('inventory_movements')->restrictOnDelete();
        });

        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_return_line_id')->nullable()->after('goods_receipt_line_id');
            $table->index(['organization_id', 'supplier_return_line_id'], 'icm_srt_line_idx');
            $table->foreign(['organization_id', 'supplier_return_line_id'], 'icm_srt_line_fk')->references(['organization_id', 'id'])->on('supplier_return_lines')->restrictOnDelete();
        });

        Schema::create('supplier_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('supplier_return_id')->nullable();
            $table->unsignedBigInteger('supplier_invoice_id')->nullable(); // the invoice it corrects, when known
            $table->string('internal_number', 32);
            $table->string('credit_note_number', 64); // the supplier's number
            $table->string('dedupe_key', 100)->nullable();
            $table->date('credit_note_date');
            $table->char('currency_code', 3);
            $table->decimal('exchange_rate', 19, 8)->nullable();
            $table->date('exchange_rate_date')->nullable();
            $table->decimal('subtotal_ht', 19, 4)->default(0);
            $table->decimal('total_tva', 19, 4)->default(0);
            $table->decimal('total_ttc', 19, 4)->default(0);
            $table->string('status', 16)->default('draft'); // draft | approved | void
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->unsignedBigInteger('last_saved_by_user_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by_user_id')->nullable();
            $table->string('void_reason', 1000)->nullable();
            $table->unsignedInteger('row_version')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'scn_org_id_unique');
            $table->unique(['organization_id', 'internal_number'], 'scn_number_unique');
            $table->unique(['organization_id', 'supplier_id', 'dedupe_key'], 'scn_dedupe_unique');
            $table->index(['organization_id', 'supplier_id', 'status'], 'scn_supplier_status_idx');
            $table->foreign('organization_id', 'scn_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'store_id'], 'scn_store_fk')->references(['organization_id', 'id'])->on('stores')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_id'], 'scn_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_id'], 'scn_po_fk')->references(['organization_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_return_id'], 'scn_return_fk')->references(['organization_id', 'id'])->on('supplier_returns')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_invoice_id'], 'scn_invoice_fk')->references(['organization_id', 'id'])->on('supplier_invoices')->restrictOnDelete();
            $table->foreign('created_by_user_id', 'scn_created_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('last_saved_by_user_id', 'scn_saved_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('approved_by_user_id', 'scn_approved_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('voided_by_user_id', 'scn_voided_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('supplier_credit_note_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('supplier_credit_note_id');
            $table->unsignedInteger('position');
            $table->string('kind', 16); // return | price | other
            $table->string('description', 255);
            $table->unsignedBigInteger('purchase_order_line_id')->nullable();
            $table->unsignedBigInteger('supplier_return_line_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_price_ht', 19, 4);
            $table->decimal('tax_rate_percent', 7, 4)->default(0);
            $table->decimal('line_ht', 19, 4);
            $table->decimal('line_tva', 19, 4);
            $table->decimal('line_ttc', 19, 4);
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'scnl_org_id_unique');
            $table->index(['organization_id', 'supplier_return_line_id'], 'scnl_return_line_idx');
            $table->index(['organization_id', 'purchase_order_line_id'], 'scnl_po_line_idx');
            $table->foreign('organization_id', 'scnl_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'supplier_credit_note_id'], 'scnl_note_fk')->references(['organization_id', 'id'])->on('supplier_credit_notes')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_line_id'], 'scnl_po_line_fk')->references(['organization_id', 'id'])->on('purchase_order_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_return_line_id'], 'scnl_return_line_fk')->references(['organization_id', 'id'])->on('supplier_return_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'scnl_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
        });

        Schema::create('supplier_credit_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('supplier_credit_note_id');
            $table->unsignedBigInteger('obligation_id');
            $table->decimal('amount', 19, 4);
            $table->date('allocated_on');
            $table->unsignedBigInteger('allocated_by_user_id')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedBigInteger('reversed_by_user_id')->nullable();
            $table->string('reversal_reason', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'sca_org_id_unique');
            $table->index(['organization_id', 'obligation_id'], 'sca_obligation_idx');
            $table->index(['organization_id', 'supplier_credit_note_id'], 'sca_note_idx');
            $table->foreign('organization_id', 'sca_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'supplier_credit_note_id'], 'sca_note_fk')->references(['organization_id', 'id'])->on('supplier_credit_notes')->restrictOnDelete();
            $table->foreign(['organization_id', 'obligation_id'], 'sca_obligation_fk')->references(['organization_id', 'id'])->on('finance_obligations')->restrictOnDelete();
            $table->foreign('allocated_by_user_id', 'sca_allocated_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reversed_by_user_id', 'sca_reversed_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('inventory_valuation_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_credit_note_line_id')->nullable()->after('supplier_invoice_line_id');
            $table->index(['organization_id', 'supplier_credit_note_line_id'], 'ive_credit_line_idx');
            $table->foreign(['organization_id', 'supplier_credit_note_line_id'], 'ive_credit_line_fk')->references(['organization_id', 'id'])->on('supplier_credit_note_lines')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('supplier_returns')->exists() || DB::table('supplier_credit_notes')->exists()) {
            throw new RuntimeException('Refusing to drop supplier returns / credit notes: rows exist. Nothing was changed.');
        }
        Schema::table('inventory_valuation_entries', function (Blueprint $table) {
            $table->dropForeign('ive_credit_line_fk');
            $table->dropIndex('ive_credit_line_idx');
            $table->dropColumn('supplier_credit_note_line_id');
        });
        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->dropForeign('icm_srt_line_fk');
            $table->dropIndex('icm_srt_line_idx');
            $table->dropColumn('supplier_return_line_id');
        });
        Schema::dropIfExists('supplier_credit_allocations');
        Schema::dropIfExists('supplier_credit_note_lines');
        Schema::dropIfExists('supplier_credit_notes');
        Schema::dropIfExists('supplier_return_lines');
        Schema::dropIfExists('supplier_returns');
        Schema::dropIfExists('supplier_credit_note_sequences');
        Schema::dropIfExists('supplier_return_sequences');
    }
};
