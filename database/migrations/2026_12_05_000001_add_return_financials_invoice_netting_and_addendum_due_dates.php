<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FC-03.3-R2. Additive, nullable columns only; no existing row is modified.
 *
 * R01 - invoices.netted_returns: snapshot of the received returns the invoice excludes (it bills retained quantities).
 *       customer_return_lines.netted_invoice_id: the effective invoice that excluded the returned units. No foreign key:
 *       it is a pointer maintained at issuance, and selective resets delete invoices and returns in their own order.
 * R04 - customer_returns financial processing state, separate from the physical reception.
 * R06 - sales_order_addenda.due_date: the complement's own due date. NULL (historical rows) keeps the order due date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->json('netted_returns')->nullable();
        });
        Schema::table('customer_return_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('netted_invoice_id')->nullable();
            $table->index(['organization_id', 'netted_invoice_id'], 'cust_return_line_netted_idx');
        });
        Schema::table('customer_returns', function (Blueprint $table) {
            $table->string('financial_status', 24)->nullable();
            $table->dateTime('financial_processed_at')->nullable();
            $table->unsignedBigInteger('financial_processed_by_user_id')->nullable();
        });
        Schema::table('sales_order_addenda', function (Blueprint $table) {
            $table->date('due_date')->nullable();
        });
    }

    public function down(): void
    {
        // A netted invoice cannot be verified or explained without these columns.
        if (DB::table('invoices')->whereNotNull('netted_returns')->exists()) {
            throw new RuntimeException('Cannot remove invoice netting while invoices bill retained quantities.');
        }
        Schema::table('sales_order_addenda', fn (Blueprint $table) => $table->dropColumn('due_date'));
        Schema::table('customer_returns', fn (Blueprint $table) => $table->dropColumn(['financial_status', 'financial_processed_at', 'financial_processed_by_user_id']));
        Schema::table('customer_return_lines', function (Blueprint $table) {
            $table->dropIndex('cust_return_line_netted_idx');
            $table->dropColumn('netted_invoice_id');
        });
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('netted_returns'));
    }
};
