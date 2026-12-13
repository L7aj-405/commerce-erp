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
            $table->index(['organization_id', 'sales_order_line_id'], 'dnl_org_order_line_idx');
        });
        Schema::table('customer_financial_terms', function (Blueprint $table) {
            $table->boolean('partial_delivery_notes')->nullable()->after('invoice_timing');
        });
    }

    public function down(): void
    {
        Schema::table('customer_financial_terms', fn (Blueprint $table) => $table->dropColumn('partial_delivery_notes'));
        Schema::table('delivery_note_lines', function (Blueprint $table) {
            $table->dropIndex('dnl_org_order_line_idx');
            $table->dropColumn('ordered_quantity');
        });
        Schema::table('delivery_notes', fn (Blueprint $table) => $table->dropColumn('scope'));
    }
};
