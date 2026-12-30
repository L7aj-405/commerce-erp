<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CP-05 — invoice-level settlement attribution, ADDITIVE.
 *
 * A payment stays one cash event allocated to orders (payment_allocations, unchanged). This append-only ledger says which
 * invoice PART (invoice x order) the money of a payment on an order settles. Rows are signed: a release is a negative row
 * dated the day it happens, so the position at any past date is reproducible and a closed month is never rewritten.
 *
 * Invariants (maintained by InvoiceSettlementLedger under the order row lock):
 *   Σ rows (payment, order)        <= net allocation of the payment to the order (allocation - refunds)
 *   Σ rows (invoice, order)        <= the order's part of the invoice - credit notes of that part
 * Only partial / consolidated invoices are attributed. Full invoices keep their order-level rule; nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('sales_order_id');
            $table->decimal('amount', 19, 4);
            $table->date('effective_date');
            $table->string('kind', 16); // auto | manual | release
            $table->string('reason')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'invoice_id'], 'is_org_invoice_idx');
            $table->index(['organization_id', 'sales_order_id'], 'is_org_order_idx');
            $table->index(['organization_id', 'payment_id'], 'is_org_payment_idx');
            $table->foreign(['organization_id', 'payment_id'], 'is_payment_fk')->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
            $table->foreign(['organization_id', 'invoice_id'], 'is_invoice_fk')->references(['organization_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['organization_id', 'sales_order_id'], 'is_order_fk')->references(['organization_id', 'id'])->on('sales_orders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_settlements');
    }
};
