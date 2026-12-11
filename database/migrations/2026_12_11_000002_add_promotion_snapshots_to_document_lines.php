<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Immutable promotion snapshot on commercial document lines. Additive and nullable /
 * defaulted, so every existing row stays valid and unchanged.
 *
 *   promotion_id               the campaign that produced the main discount (no FK on purpose:
 *                              a deleted/archived campaign must never alter an issued document)
 *   promotion_name             campaign name at the time of the sale
 *   promotion_discount_amount  the promotional part of `discount_amount` (HT); the rest is the
 *                              manual commercial discount
 *   promotion_snapshot         full rule + calculation snapshot, written once
 */
return new class extends Migration
{
    private const TABLES = ['sales_order_lines', 'quotation_lines', 'invoice_lines'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('promotion_id')->nullable();
                $table->string('promotion_name', 160)->nullable();
                $table->decimal('promotion_discount_amount', 19, 4)->default(0);
                $table->json('promotion_snapshot')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['promotion_id', 'promotion_name', 'promotion_discount_amount', 'promotion_snapshot']);
            });
        }
    }
};
