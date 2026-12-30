<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-02 (P-01, P-05): purchase-order line price provenance and documented short-close.
 *
 * - price_source: 'catalog' (supplier catalogue proposal) | 'manual' (entered by a user) | NULL (legacy / not yet known).
 *   Existing lines keep NULL: no price is backfilled or inferred.
 * - closed_quantity: the part of an ordered quantity the buyer closed without receiving it ("solder le reliquat").
 *   received_quantity + closed_quantity <= quantity is enforced by the close action under lock.
 * - purchase_orders.closed_short_at: set when at least one line was closed short.
 *
 * Additive only; the sandbox mirror tables get the same columns. down() drops only these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['purchase_order_lines' => 'pol', 'sandbox_purchase_order_lines' => 'sbx_pol'] as $table => $prefix) {
            Schema::table($table, function (Blueprint $table) use ($prefix) {
                $table->string('price_source', 16)->nullable()->after('unit_price');
                $table->timestamp('price_updated_at')->nullable()->after('price_source');
                $table->unsignedBigInteger('price_updated_by_user_id')->nullable()->after('price_updated_at');
                $table->decimal('closed_quantity', 19, 4)->default(0)->after('received_quantity');
                $table->timestamp('closed_at')->nullable()->after('closed_quantity');
                $table->unsignedBigInteger('closed_by_user_id')->nullable()->after('closed_at');
                $table->string('close_reason', 500)->nullable()->after('closed_by_user_id');

                $table->foreign('price_updated_by_user_id', "{$prefix}_price_by_fk")->references('id')->on('users')->nullOnDelete();
                $table->foreign('closed_by_user_id', "{$prefix}_closed_by_fk")->references('id')->on('users')->nullOnDelete();
            });
        }

        foreach (['purchase_orders', 'sandbox_purchase_orders'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->timestamp('closed_short_at')->nullable()->after('cancelled_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['purchase_orders', 'sandbox_purchase_orders'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn('closed_short_at'));
        }

        foreach (['purchase_order_lines' => 'pol', 'sandbox_purchase_order_lines' => 'sbx_pol'] as $table => $prefix) {
            Schema::table($table, function (Blueprint $table) use ($prefix) {
                $table->dropForeign("{$prefix}_price_by_fk");
                $table->dropForeign("{$prefix}_closed_by_fk");
                $table->dropColumn(['price_source', 'price_updated_at', 'price_updated_by_user_id', 'closed_quantity', 'closed_at', 'closed_by_user_id', 'close_reason']);
            });
        }
    }
};
