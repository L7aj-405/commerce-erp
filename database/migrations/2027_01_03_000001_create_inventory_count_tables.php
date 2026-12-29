<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * INV-01 T01 (R-19, D-C7): physical inventory count sessions. Live only (no sandbox mirror, pages 404 in Test Mode).
 *
 * - inventory_count_sessions (+ sequence INV-YYYY-####): one warehouse, mode cut_off | frozen, blind flag, lifecycle
 *   draft → counting → review → approved → posted → closed | cancelled. Lock level 12.
 * - inventory_count_lines: frozen snapshot (on_hand, reserved, in-transit out, quarantine, average, value), expected /
 *   counted / variance, approvals required, posted movement.
 * - inventory_count_entries: append-only counts per round, with on_hand and in-transit captured under the balance lock.
 * - inventory_count_approvals: one row per (line, level); level 2 only above the D-C7 thresholds.
 * - inventory_balances.count_freeze_session_id: frozen-mode marker read by InventoryBalanceLocker under the row lock.
 * - organizations.inventory_count_quantity_threshold / inventory_count_value_threshold: D-C7 second-approval thresholds
 *   (NULL = rule off).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->decimal('inventory_count_quantity_threshold', 19, 4)->nullable();
            $table->decimal('inventory_count_value_threshold', 19, 4)->nullable();
        });

        Schema::create('inventory_count_sequences', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id');
            $table->unsignedSmallInteger('year');
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();
            $table->primary(['organization_id', 'year']);
            $table->foreign('organization_id', 'ics_seq_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('inventory_count_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('session_number', 32);
            $table->string('mode', 16)->default('cut_off'); // cut_off | frozen
            $table->boolean('blind')->default(true);
            $table->string('status', 16)->default('draft');
            $table->date('count_date');
            $table->json('scope')->nullable(); // {category_ids, brand_ids, product_ids, include_zero_stock}
            $table->string('title', 160)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('line_count')->default(0);
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->unsignedBigInteger('started_by_user_id')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by_user_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by_user_id')->nullable();
            $table->string('archive_path', 255)->nullable();
            $table->char('archive_sha256', 64)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->string('cancel_reason', 1000)->nullable();
            $table->unsignedInteger('row_version')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'icsn_org_id_unique');
            $table->unique(['organization_id', 'session_number'], 'icsn_number_unique');
            $table->index(['organization_id', 'status'], 'icsn_status_idx');
            $table->index(['organization_id', 'warehouse_id', 'count_date'], 'icsn_wh_date_idx');
            $table->foreign('organization_id', 'icsn_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'warehouse_id'], 'icsn_wh_fk')->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
            foreach (['created_by', 'started_by', 'submitted_by', 'posted_by', 'closed_by', 'cancelled_by'] as $actor) {
                $table->foreign($actor.'_user_id', 'icsn_'.$actor.'_fk')->references('id')->on('users')->nullOnDelete();
            }
        });

        Schema::create('inventory_count_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('inventory_count_session_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedSmallInteger('round')->default(1);
            $table->string('status', 24)->default('pending'); // pending | counted | recount_requested | approved | posted
            $table->boolean('added_during_count')->default(false);
            $table->decimal('snapshot_on_hand', 19, 4)->default(0);
            $table->decimal('snapshot_reserved', 19, 4)->default(0);
            $table->decimal('snapshot_in_transit', 19, 4)->default(0);
            $table->decimal('snapshot_quarantine', 19, 4)->default(0);
            $table->decimal('snapshot_average_cost', 19, 4)->nullable();
            $table->decimal('expected_quantity', 19, 4)->nullable();
            $table->decimal('counted_quantity', 19, 4)->nullable();
            $table->decimal('variance_quantity', 19, 4)->nullable();
            $table->decimal('variance_unit_cost', 19, 4)->nullable();
            $table->decimal('variance_value', 19, 4)->nullable(); // NULL = unknown, never 0 (D-C7d)
            $table->unsignedTinyInteger('approvals_required')->default(0);
            $table->unsignedBigInteger('posted_movement_id')->nullable();
            $table->unsignedInteger('row_version')->default(0);
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'icl_org_id_unique');
            $table->unique(['inventory_count_session_id', 'product_variant_id'], 'icl_variant_unique');
            $table->unique(['organization_id', 'posted_movement_id'], 'icl_movement_unique');
            $table->index(['organization_id', 'product_variant_id'], 'icl_variant_idx');
            $table->foreign('organization_id', 'icl_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'inventory_count_session_id'], 'icl_session_fk')->references(['organization_id', 'id'])->on('inventory_count_sessions')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'icl_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            $table->foreign(['organization_id', 'posted_movement_id'], 'icl_movement_fk')->references(['organization_id', 'id'])->on('inventory_movements')->restrictOnDelete();
        });

        Schema::create('inventory_count_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('inventory_count_line_id');
            $table->unsignedSmallInteger('round');
            $table->decimal('quantity', 19, 4);
            $table->decimal('on_hand_at_entry', 19, 4);
            $table->decimal('in_transit_at_entry', 19, 4)->default(0);
            $table->unsignedBigInteger('voids_entry_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('counted_by_user_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['organization_id', 'id'], 'ice_org_id_unique');
            $table->unique(['organization_id', 'voids_entry_id'], 'ice_voids_unique');
            $table->index(['inventory_count_line_id', 'round'], 'ice_line_round_idx');
            $table->foreign('organization_id', 'ice_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'inventory_count_line_id'], 'ice_line_fk')->references(['organization_id', 'id'])->on('inventory_count_lines')->restrictOnDelete();
            $table->foreign(['organization_id', 'voids_entry_id'], 'ice_voids_fk')->references(['organization_id', 'id'])->on('inventory_count_entries')->restrictOnDelete();
            $table->foreign('counted_by_user_id', 'ice_counted_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('inventory_count_approvals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('inventory_count_line_id');
            $table->unsignedSmallInteger('round');
            $table->unsignedTinyInteger('level');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['organization_id', 'id'], 'ica_org_id_unique');
            $table->unique(['inventory_count_line_id', 'round', 'level'], 'ica_line_level_unique');
            $table->foreign('organization_id', 'ica_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'inventory_count_line_id'], 'ica_line_fk')->references(['organization_id', 'id'])->on('inventory_count_lines')->restrictOnDelete();
            $table->foreign('approved_by_user_id', 'ica_approved_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        // Live table only: count sessions never touch the Test Mode ledger.
        Schema::table('inventory_balances', function (Blueprint $table) {
            $table->unsignedBigInteger('count_freeze_session_id')->nullable();
            $table->index(['organization_id', 'count_freeze_session_id'], 'inv_bal_freeze_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_count_sessions')->exists()) {
            throw new RuntimeException('Refusing to drop the inventory count tables: count sessions exist. Nothing was changed.');
        }
        Schema::table('inventory_balances', function (Blueprint $table) {
            $table->dropIndex('inv_bal_freeze_idx');
            $table->dropColumn('count_freeze_session_id');
        });
        Schema::dropIfExists('inventory_count_approvals');
        Schema::dropIfExists('inventory_count_entries');
        Schema::dropIfExists('inventory_count_lines');
        Schema::dropIfExists('inventory_count_sessions');
        Schema::dropIfExists('inventory_count_sequences');
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn(['inventory_count_quantity_threshold', 'inventory_count_value_threshold']));
    }
};
