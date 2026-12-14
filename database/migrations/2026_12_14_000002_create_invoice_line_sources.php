<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CP-04: the commercial source of every invoiced quantity.
 * - invoices.scope: 'full' (one versioned family per order - every historical invoice), 'partial' (selected delivered
 *   quantities / delivery notes of one order) or 'consolidated' (several delivery notes and/or orders of one customer).
 * - invoice_line_sources: invoice line <- order line (and delivery-note line when invoiced from a BL), with the quantity
 *   and the exact amounts it carries.
 * Backfill (deterministic, no invention): every existing invoice line that references an order line gets one source row
 * with its own quantity and amounts; lines without an order line are left unsourced and reported by
 * `php artisan invoices:source-report`. Expand-only: nothing is dropped or rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('scope', 16)->default('full')->after('status');
        });
        Schema::table('customer_financial_terms', function (Blueprint $table) {
            // NULL = inherit the organization policy for partial / consolidated invoicing.
            $table->boolean('partial_invoicing')->nullable()->after('partial_delivery_notes');
        });
        Schema::create('invoice_line_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('invoice_line_id');
            $table->unsignedBigInteger('sales_order_id');
            $table->unsignedBigInteger('sales_order_line_id');
            $table->unsignedBigInteger('delivery_note_line_id')->nullable();
            $table->decimal('quantity', 19, 4);
            foreach (['subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax'] as $amount) {
                $table->decimal($amount, 19, 4)->default(0);
            }
            $table->timestamps();
            $table->index(['organization_id', 'sales_order_line_id'], 'ils_org_order_line_idx');
            $table->index(['organization_id', 'sales_order_id'], 'ils_org_order_idx');
            $table->index(['organization_id', 'delivery_note_line_id'], 'ils_org_dnl_idx');
            $table->index(['organization_id', 'invoice_id'], 'ils_org_invoice_idx');
            $table->unique(['organization_id', 'invoice_line_id', 'delivery_note_line_id'], 'ils_line_dnl_unique');
            // Tenant-scoped references (organization_id, id), like the rest of the document model.
            $table->foreign(['organization_id', 'invoice_id'], 'ils_invoice_fk')->references(['organization_id', 'id'])->on('invoices')->cascadeOnDelete();
            $table->foreign(['organization_id', 'invoice_line_id'], 'ils_invoice_line_fk')->references(['organization_id', 'id'])->on('invoice_lines')->cascadeOnDelete();
            $table->foreign(['organization_id', 'sales_order_id'], 'ils_order_fk')->references(['organization_id', 'id'])->on('sales_orders')->restrictOnDelete();
            $table->foreign(['organization_id', 'sales_order_line_id'], 'ils_order_line_fk')->references(['organization_id', 'id'])->on('sales_order_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'delivery_note_line_id'], 'ils_dn_line_fk')->references(['organization_id', 'id'])->on('delivery_note_lines')->restrictOnDelete();
        });

        $this->backfill();
    }

    /** Existing full-scope invoice lines -> one source each (new full invoices: InvoiceLineSource::recordFullInvoice()). */
    private function backfill(): void
    {
        DB::table('invoice_line_sources')->insertUsing(
            ['organization_id', 'invoice_id', 'invoice_line_id', 'sales_order_id', 'sales_order_line_id', 'quantity',
                'subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax', 'created_at', 'updated_at'],
            DB::table('invoice_lines as l')->join('invoices as i', fn ($j) => $j->on('i.id', '=', 'l.invoice_id')->on('i.organization_id', '=', 'l.organization_id'))
                ->join('sales_order_lines as sol', fn ($j) => $j->on('sol.id', '=', 'l.sales_order_line_id')->on('sol.sales_order_id', '=', 'i.sales_order_id'))
                ->whereNull('i.sandbox_id')
                ->select(['l.organization_id', 'l.invoice_id', 'l.id', 'i.sales_order_id', 'l.sales_order_line_id', 'l.quantity',
                    'l.subtotal_excl_tax', 'l.discount_amount', 'l.taxable_amount', 'l.tax_amount', 'l.total_incl_tax', 'l.created_at', 'l.updated_at']),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_line_sources');
        Schema::table('customer_financial_terms', fn (Blueprint $table) => $table->dropColumn('partial_invoicing'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('scope'));
    }
};
