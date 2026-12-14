<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CP-06 — returns against partial / consolidated invoices and per-line stock disposition, ADDITIVE.
 *
 * - customer_return_lines.invoice_line_id: the partial / consolidated invoice line a returned quantity is credited
 *   against (NULL = not invoiced, or the order's full invoice: historical rule unchanged).
 * - customer_return_lines.disposition: per-line physical outcome (resalable | damaged | quarantine | no_return); NULL keeps
 *   the historical header rule (restock -> resalable, damaged -> nothing re-enters stock). Existing rows stay NULL.
 * - inventory_condition_movements: signed ledger of returned units held OUTSIDE sellable stock, by condition
 *   (quarantine | damaged). A quarantine release moves units into on-hand through an inventory movement; a write-off
 *   only closes the held quantity. Sellable balances are never touched by holding.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_return_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_line_id')->nullable()->after('sales_order_line_id');
            $table->string('disposition', 16)->nullable()->after('warehouse_id');
            $table->index(['organization_id', 'invoice_line_id'], 'crl_org_invoice_line_idx');
            $table->foreign(['organization_id', 'invoice_line_id'], 'crl_invoice_line_fk')->references(['organization_id', 'id'])->on('invoice_lines')->restrictOnDelete();
        });

        Schema::create('inventory_condition_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('customer_return_line_id')->nullable();
            $table->string('condition', 16); // quarantine | damaged
            $table->string('kind', 16); // received | released | written_off
            $table->decimal('quantity', 19, 4); // signed: + held, - released / written off
            $table->unsignedBigInteger('inventory_movement_id')->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('performed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['organization_id', 'warehouse_id', 'product_variant_id', 'condition'], 'icm_balance_idx');
            $table->unique(['organization_id', 'customer_return_line_id', 'kind'], 'icm_return_line_kind_unique');
            $table->foreign(['organization_id', 'warehouse_id'], 'icm_warehouse_fk')->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'icm_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign(['organization_id', 'customer_return_line_id'], 'icm_return_line_fk')->references(['organization_id', 'id'])->on('customer_return_lines')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_condition_movements');
        Schema::table('customer_return_lines', function (Blueprint $table) {
            $table->dropForeign('crl_invoice_line_fk');
            $table->dropIndex('crl_org_invoice_line_idx');
            $table->dropColumn(['invoice_line_id', 'disposition']);
        });
    }
};
