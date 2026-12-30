<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-08 T01 (P8-1, P8-2): a supplier advance is a posted outgoing payment whose allocations stay below its amount. Additive
 * only: existing payments are not advances, existing allocations take effect on their payment date (effective_date NULL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_outgoing_payments', function (Blueprint $table) {
            $table->boolean('is_advance')->default(false)->after('status');
        });
        Schema::table('finance_outgoing_payment_allocations', function (Blueprint $table) {
            $table->date('effective_date')->nullable()->after('amount'); // NULL = the payment date (allocated with the payment)
            $table->unsignedBigInteger('allocated_by_user_id')->nullable()->after('effective_date');
            $table->foreign('allocated_by_user_id', 'fin_out_alloc_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('finance_outgoing_payment_allocations', function (Blueprint $table) {
            $table->dropForeign('fin_out_alloc_by_fk');
            $table->dropColumn(['effective_date', 'allocated_by_user_id']);
        });
        Schema::table('finance_outgoing_payments', function (Blueprint $table) {
            $table->dropColumn('is_advance');
        });
    }
};
