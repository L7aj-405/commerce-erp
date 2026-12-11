<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bonus ("Offert") lines created by Buy X Get Y campaigns. Additive: every existing row keeps
 * is_bonus = false. A bonus line is a real catalogue line (own stock allocation, inventory
 * movement and invoice line) priced at zero through a 100% promotion discount.
 *
 *   bonus_promotion_id     the campaign that granted it (no FK: archiving never alters a document)
 *   bonus_source_line_id   the paid line whose quantity earned it
 *
 * The unique key makes a duplicate bonus for the same paid line and campaign impossible, even if
 * two requests race.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->boolean('is_bonus')->default(false);
            $table->unsignedBigInteger('bonus_promotion_id')->nullable();
            $table->unsignedBigInteger('bonus_source_line_id')->nullable();
            $table->unique(['sales_order_id', 'bonus_promotion_id', 'bonus_source_line_id'], 'sol_bonus_unique');
        });
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->boolean('is_bonus')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->dropUnique('sol_bonus_unique');
            $table->dropColumn(['is_bonus', 'bonus_promotion_id', 'bonus_source_line_id']);
        });
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropColumn('is_bonus');
        });
    }
};
