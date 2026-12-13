<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CP-02: per-customer override of the invoice timing (App\Enums\InvoiceTiming). Additive and nullable: NULL = inherit the
 * organization default, so every existing customer keeps the historical behaviour (invoice from confirmation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_financial_terms', function (Blueprint $table) {
            $table->string('invoice_timing', 24)->nullable()->after('invoicing_policy');
        });
    }

    public function down(): void
    {
        Schema::table('customer_financial_terms', function (Blueprint $table) {
            $table->dropColumn('invoice_timing');
        });
    }
};
