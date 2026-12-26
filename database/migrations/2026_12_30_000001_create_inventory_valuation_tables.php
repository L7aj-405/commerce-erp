<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-06 T01 (R-16, I-7, D-C1..D-C6): perpetual weighted-average valuation per organisation.
 *
 * - inventory_cost_states: one row per (organisation, variant) — valued quantity, unvalued quantity (L1 legacy / unknown
 *   cost, never zero), total value, average. Lock level 11.
 * - inventory_valuation_entries: immutable ledger, the single source of value (state = Σ entries where affects_state).
 *   One entry per movement created after deployment (one per PO-line portion for a split sales-order receipt);
 *   legacy movements have none. Declarations and invoice price
 *   differences are entries without a movement.
 * - inventory_opening_valuations (+ lines, sequence VO-): L2 authorised opening valuation (prepared, approved by another
 *   user, reversible while nothing happened after it).
 * - purchase_orders / supplier_invoices exchange_rate + exchange_rate_date: D-C5 rate snapshot to the base currency;
 *   supplier_invoices.valuation_tracked_at marks invoices that take part in price-difference matching (D-C2).
 *
 * Live only (P6-5): no sandbox mirror for the valuation tables; the rate columns are mirrored on sandbox_purchase_orders
 * because Test Mode purchase orders share the form.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_cost_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('valued_quantity', 19, 4)->default(0);
            $table->decimal('unvalued_quantity', 19, 4)->default(0);
            $table->decimal('total_value', 19, 4)->default(0);
            $table->decimal('average_cost', 19, 4)->nullable();
            $table->unsignedBigInteger('last_entry_id')->nullable();
            $table->unsignedInteger('row_version')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'ics_org_id_unique');
            $table->unique(['organization_id', 'product_variant_id'], 'ics_variant_unique');
            $table->foreign('organization_id', 'ics_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'ics_variant_fk')
                ->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
        });

        Schema::create('inventory_opening_valuation_sequences', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->primary();
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();
            $table->foreign('organization_id', 'iov_seq_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('inventory_opening_valuations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('valuation_number', 32);
            $table->string('status', 16)->default('draft'); // draft | approved | reversed | cancelled
            $table->date('cut_off_date');
            $table->date('effective_date')->nullable();
            $table->string('reason', 1000);
            $table->unsignedBigInteger('prepared_by_user_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedBigInteger('reversed_by_user_id')->nullable();
            $table->string('reversal_reason', 1000)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->unsignedInteger('row_version')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'iov_org_id_unique');
            $table->unique(['organization_id', 'valuation_number'], 'iov_number_unique');
            $table->index(['organization_id', 'status'], 'iov_status_idx');
            $table->foreign('organization_id', 'iov_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('prepared_by_user_id', 'iov_prepared_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('approved_by_user_id', 'iov_approved_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reversed_by_user_id', 'iov_reversed_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancelled_by_user_id', 'iov_cancelled_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('inventory_opening_valuation_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('inventory_opening_valuation_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_cost', 19, 4);
            $table->boolean('zero_declared')->default(false);
            $table->string('note', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'iovl_org_id_unique');
            $table->unique(['inventory_opening_valuation_id', 'product_variant_id'], 'iovl_variant_unique');
            $table->foreign('organization_id', 'iovl_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'inventory_opening_valuation_id'], 'iovl_header_fk')
                ->references(['organization_id', 'id'])->on('inventory_opening_valuations')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'iovl_variant_fk')
                ->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
        });

        Schema::create('inventory_valuation_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            // initialisation | movement | opening_declaration | opening_reversal | price_adjustment | price_adjustment_reversal
            $table->string('entry_type', 32);
            $table->unsignedBigInteger('inventory_movement_id')->nullable();
            $table->date('effective_date');
            // po_price | invoice_price | declared_opening | zero_declared | average | transfer | unvalued
            $table->string('cost_source', 24);
            $table->string('cost_component', 24)->default('purchase_price');
            $table->boolean('affects_state')->default(true);
            $table->decimal('quantity', 19, 4)->default(0);
            $table->decimal('valued_quantity_delta', 19, 4)->default(0);
            $table->decimal('unvalued_quantity_delta', 19, 4)->default(0);
            $table->decimal('unit_cost', 19, 4)->nullable();
            $table->decimal('value_delta', 19, 4)->default(0);
            $table->decimal('expense_amount', 19, 4)->default(0);
            $table->char('base_currency_code', 3);
            $table->char('currency_code', 3)->nullable();
            $table->decimal('original_unit_cost', 19, 4)->nullable();
            $table->decimal('exchange_rate', 19, 8)->nullable();
            $table->date('exchange_rate_date')->nullable();
            $table->string('unvalued_reason', 32)->nullable(); // legacy | missing_price | missing_exchange_rate | no_average
            $table->decimal('matched_quantity', 19, 4)->nullable(); // price adjustments: quantity covered
            $table->decimal('received_unit_cost', 19, 4)->nullable(); // price adjustments / reversals: receipt cost basis
            $table->unsignedBigInteger('purchase_order_line_id')->nullable();
            $table->unsignedBigInteger('supplier_invoice_line_id')->nullable();
            $table->unsignedBigInteger('inventory_opening_valuation_line_id')->nullable();
            $table->unsignedBigInteger('reverses_entry_id')->nullable();
            $table->decimal('valued_quantity_after', 19, 4);
            $table->decimal('unvalued_quantity_after', 19, 4);
            $table->decimal('value_after', 19, 4);
            $table->decimal('average_after', 19, 4)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['organization_id', 'id'], 'ive_org_id_unique');
            // One entry per movement, except a sales-order receipt split over several PO lines (one entry per portion).
            $table->index(['organization_id', 'inventory_movement_id'], 'ive_movement_idx');
            $table->unique(['organization_id', 'reverses_entry_id'], 'ive_reverses_unique');
            $table->index(['organization_id', 'product_variant_id', 'id'], 'ive_variant_idx');
            $table->index(['organization_id', 'effective_date'], 'ive_date_idx');
            $table->index(['organization_id', 'purchase_order_line_id'], 'ive_po_line_idx');
            $table->index(['organization_id', 'supplier_invoice_line_id'], 'ive_invoice_line_idx');
            $table->foreign('organization_id', 'ive_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'ive_variant_fk')
                ->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign(['organization_id', 'warehouse_id'], 'ive_wh_fk')
                ->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
            $table->foreign(['organization_id', 'inventory_movement_id'], 'ive_movement_fk')
                ->references(['organization_id', 'id'])->on('inventory_movements')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_order_line_id'], 'ive_po_line_fk')
                ->references(['organization_id', 'id'])->on('purchase_order_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_invoice_line_id'], 'ive_invoice_line_fk')
                ->references(['organization_id', 'id'])->on('supplier_invoice_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'inventory_opening_valuation_line_id'], 'ive_opening_line_fk')
                ->references(['organization_id', 'id'])->on('inventory_opening_valuation_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'reverses_entry_id'], 'ive_reverses_fk')
                ->references(['organization_id', 'id'])->on('inventory_valuation_entries')->restrictOnDelete();
            $table->foreign('created_by_user_id', 'ive_created_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        foreach (['purchase_orders', 'sandbox_purchase_orders', 'supplier_invoices'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) {
                $table->decimal('exchange_rate', 19, 8)->nullable()->after('currency_code');
                $table->date('exchange_rate_date')->nullable()->after('exchange_rate');
            });
        }
        // Invoices approved after deployment take part in price-difference matching; legacy approved invoices (NULL) never
        // match receipts valued after deployment (their quantities covered unvalued legacy receipts).
        Schema::table('supplier_invoices', fn (Blueprint $table) => $table->timestamp('valuation_tracked_at')->nullable()->after('approved_at'));
    }

    public function down(): void
    {
        if (DB::table('inventory_valuation_entries')->exists() || DB::table('inventory_opening_valuations')->exists()) {
            throw new RuntimeException('Refusing to drop the inventory valuation tables: valuation entries or opening valuations exist. Nothing was changed.');
        }
        if (Schema::hasColumn('supplier_invoices', 'valuation_tracked_at')) {
            Schema::table('supplier_invoices', fn (Blueprint $table) => $table->dropColumn('valuation_tracked_at'));
        }
        foreach (['supplier_invoices', 'sandbox_purchase_orders', 'purchase_orders'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'exchange_rate')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn(['exchange_rate', 'exchange_rate_date']));
            }
        }
        Schema::dropIfExists('inventory_valuation_entries');
        Schema::dropIfExists('inventory_opening_valuation_lines');
        Schema::dropIfExists('inventory_opening_valuations');
        Schema::dropIfExists('inventory_opening_valuation_sequences');
        Schema::dropIfExists('inventory_cost_states');
    }
};
