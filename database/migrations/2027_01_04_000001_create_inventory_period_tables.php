<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * INV-02 T01 (P-35, R-20, R-21): inventory period closure and period-end snapshots. Live only.
 *
 * - inventory_period_locks: one row per organisation, `closed_through` = last closed day. Read with a SHARED lock by every
 *   movement and valuation-entry insert (InventoryClosedPeriodGuard); closing / reopening takes it exclusively.
 * - inventory_period_closures: one row per closing (period_end, status closed | reopened, totals, actors, reopen reason).
 * - inventory_period_snapshots: immutable rows of a closing — per (warehouse, variant) quantity (and quarantine held), and
 *   per variant (warehouse_id NULL) the organisation valuation: valued / unvalued / untracked quantity, value, average,
 *   valuation_available. Unknown values are NULL, never zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_period_locks', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->primary();
            $table->date('closed_through')->nullable();
            $table->timestamps();
            $table->foreign('organization_id', 'ipl_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('inventory_period_closures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->date('period_start')->nullable(); // previous closed day + 1; NULL for the first closing
            $table->date('period_end');
            $table->string('status', 16)->default('closed'); // closed | reopened
            $table->decimal('total_quantity', 19, 4)->default(0);
            $table->decimal('valued_quantity', 19, 4)->default(0);
            $table->decimal('unvalued_quantity', 19, 4)->default(0);
            $table->decimal('untracked_quantity', 19, 4)->default(0);
            $table->decimal('total_value', 19, 4)->default(0);
            $table->unsignedInteger('snapshot_rows')->default(0);
            $table->string('notes', 1000)->nullable();
            $table->unsignedBigInteger('closed_by_user_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('reopened_by_user_id')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->string('reopen_reason', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'ipc_org_id_unique');
            $table->index(['organization_id', 'status', 'period_end'], 'ipc_status_end_idx');
            $table->foreign('organization_id', 'ipc_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('closed_by_user_id', 'ipc_closed_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reopened_by_user_id', 'ipc_reopened_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('inventory_period_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('inventory_period_closure_id');
            $table->unsignedBigInteger('warehouse_id')->nullable(); // NULL = organisation valuation row of the variant
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 19, 4)->default(0);
            $table->decimal('quarantine_quantity', 19, 4)->default(0);
            $table->decimal('valued_quantity', 19, 4)->nullable();
            $table->decimal('unvalued_quantity', 19, 4)->nullable();
            $table->decimal('untracked_quantity', 19, 4)->nullable();
            $table->decimal('value', 19, 4)->nullable();
            $table->decimal('average_cost', 19, 4)->nullable();
            $table->boolean('valuation_available')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['organization_id', 'id'], 'ips_org_id_unique');
            $table->index(['inventory_period_closure_id', 'product_variant_id'], 'ips_closure_variant_idx');
            $table->foreign('organization_id', 'ips_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'inventory_period_closure_id'], 'ips_closure_fk')->references(['organization_id', 'id'])->on('inventory_period_closures')->restrictOnDelete();
            $table->foreign(['organization_id', 'warehouse_id'], 'ips_wh_fk')->references(['organization_id', 'id'])->on('warehouses')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'ips_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
        });

        // Pre-create the lock row of every existing organisation so the guard's shared read always finds a row.
        $now = now();
        DB::table('organizations')->orderBy('id')->pluck('id')->chunk(500)->each(function ($ids) use ($now) {
            DB::table('inventory_period_locks')->insertOrIgnore($ids->map(fn ($id) => ['organization_id' => $id, 'closed_through' => null, 'created_at' => $now, 'updated_at' => $now])->all());
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_period_closures')->exists()) {
            throw new RuntimeException('Refusing to drop the inventory period tables: closings exist. Nothing was changed.');
        }
        Schema::dropIfExists('inventory_period_snapshots');
        Schema::dropIfExists('inventory_period_closures');
        Schema::dropIfExists('inventory_period_locks');
    }
};
