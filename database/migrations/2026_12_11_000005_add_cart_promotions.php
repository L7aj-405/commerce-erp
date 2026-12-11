<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Basket-level promotions. Additive: every existing row keeps a zero cart promotion.
 *
 *   promotions.allows_manual_discount   whether a seller may add a manual discount on top
 *   sales_orders.cart_promotion_*       the basket discount currently earned by the draft (HT), with the
 *                                        campaigns, the eligible lines and the per-line allocation as a snapshot
 *   invoices.cart_promotion_*           the immutable copy taken when the invoice is created
 *
 * No foreign key on the document side: archiving a campaign never alters a document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->boolean('allows_manual_discount')->default(true);
        });
        foreach (['sales_orders', 'invoices'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('cart_promotion_id')->nullable();
                $table->string('cart_promotion_name', 200)->nullable();
                $table->decimal('cart_promotion_amount', 19, 4)->default(0);
                $table->json('cart_promotion_snapshot')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['sales_orders', 'invoices'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['cart_promotion_id', 'cart_promotion_name', 'cart_promotion_amount', 'cart_promotion_snapshot']);
            });
        }
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropColumn('allows_manual_discount');
        });
    }
};
