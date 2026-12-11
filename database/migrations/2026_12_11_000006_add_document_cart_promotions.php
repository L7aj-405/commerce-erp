<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Basket promotions on quotations and non-POS sales orders. Additive.
 *
 *   *_lines.cart_promotion_share   the HT share of the basket discount carried by the line (already inside
 *                                  discount_amount / taxable_amount / total_incl_tax; kept separately so a
 *                                  re-evaluation never compounds and the manual discount stays readable)
 *   quotations.cart_promotion_*    the header record, copied from the quote to its order on conversion
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales_order_lines', 'quotation_lines'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->decimal('cart_promotion_share', 19, 4)->default(0);
            });
        }
        Schema::table('quotations', function (Blueprint $table) {
            $table->unsignedBigInteger('cart_promotion_id')->nullable();
            $table->string('cart_promotion_name', 200)->nullable();
            $table->decimal('cart_promotion_amount', 19, 4)->default(0);
            $table->json('cart_promotion_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropColumn(['cart_promotion_id', 'cart_promotion_name', 'cart_promotion_amount', 'cart_promotion_snapshot']);
        });
        foreach (['sales_order_lines', 'quotation_lines'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('cart_promotion_share');
            });
        }
    }
};
