<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UAT-FIX-01 T24 — quarantine inspections decide each quantity explicitly, ADDITIVE.
 *
 * Before: one inspection per return line (unique organization × line × kind), and every unit not restocked was written
 * off implicitly. Now an inspection records explicit released / written-off quantities, the rest STAYS held, and a later
 * inspection can decide it. Replays are absorbed by the inspection's own operation key (unique per line × kind × key),
 * no longer by "one row per kind".
 *
 * Existing rows keep operation_key = 'legacy' (one per line × kind, exactly as before), so history is unchanged.
 * The new unique index is created BEFORE the old one is dropped: on MySQL it also serves the composite foreign key
 * icm_return_line_fk (organization_id, customer_return_line_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->string('operation_key', 64)->default('legacy')->after('kind');
        });
        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->unique(['organization_id', 'customer_return_line_id', 'kind', 'operation_key'], 'icm_line_kind_operation_unique');
        });
        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->dropUnique('icm_return_line_kind_unique');
        });
    }

    /** Only reversible while no line has more than one released / written-off row (i.e. before a split inspection). */
    public function down(): void
    {
        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->unique(['organization_id', 'customer_return_line_id', 'kind'], 'icm_return_line_kind_unique');
        });
        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->dropUnique('icm_line_kind_operation_unique');
        });
        Schema::table('inventory_condition_movements', function (Blueprint $table) {
            $table->dropColumn('operation_key');
        });
    }
};
