<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CP-03: partial and multiple delivery notes per order. Additive only.
 * - delivery_notes.scope: 'full' (every existing note, unchanged behaviour) or 'partial' (selected quantities).
 * - delivery_note_lines.ordered_quantity: the order-line quantity at the time the line was documented (display/audit).
 * - customer_financial_terms.partial_delivery_notes: customer override (NULL = inherit the organization policy).
 * The quantity ledger (Σ active delivery-note quantities per order line) is computed, never stored twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_notes', function (Blueprint $table) {
            $table->string('scope', 16)->default('full')->after('status');
        });
        Schema::table('delivery_note_lines', function (Blueprint $table) {
            $table->decimal('ordered_quantity', 19, 4)->nullable()->after('quantity');
            // Kept by a rollback on MySQL (see down()): only created when absent, so a re-run after a rollback works.
            if (! Schema::hasIndex('delivery_note_lines', 'dnl_org_order_line_idx')) {
                $table->index(['organization_id', 'sales_order_line_id'], 'dnl_org_order_line_idx');
            }
        });
        Schema::table('customer_financial_terms', function (Blueprint $table) {
            $table->boolean('partial_delivery_notes')->nullable()->after('invoice_timing');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('customer_financial_terms', 'partial_delivery_notes')) {
            Schema::table('customer_financial_terms', fn (Blueprint $table) => $table->dropColumn('partial_delivery_notes'));
        }
        // MySQL adopts dnl_org_order_line_idx for delivery_line_sales_fk (organization_id, sales_order_line_id) and drops
        // the FK's own implicit index: the index is then exactly what that FK needs and is kept (dropping it is refused).
        $servesForeignKey = collect(Schema::getForeignKeys('delivery_note_lines'))
            ->contains(fn (array $fk) => $fk['columns'] === ['organization_id', 'sales_order_line_id']);
        Schema::table('delivery_note_lines', function (Blueprint $table) use ($servesForeignKey) {
            if (! $servesForeignKey && Schema::hasIndex('delivery_note_lines', 'dnl_org_order_line_idx')) {
                $table->dropIndex('dnl_org_order_line_idx');
            }
            if (Schema::hasColumn('delivery_note_lines', 'ordered_quantity')) {
                $table->dropColumn('ordered_quantity');
            }
        });
        if (Schema::hasColumn('delivery_notes', 'scope')) {
            Schema::table('delivery_notes', fn (Blueprint $table) => $table->dropColumn('scope'));
        }
    }
};
