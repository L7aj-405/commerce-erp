<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Centralised Promotions & Remises (Phase 02). Purely additive: two new tables,
 * no existing column or row is touched. Catalogue prices are never overwritten —
 * a promotion is evaluated at line-pricing time and snapshotted on the document line.
 *
 * Monetary values (`value`, tier values) are entered on `amount_basis` (ttc = the
 * public price, the default; ht) and converted per line with the exact-decimal
 * tax engine, so the existing tax and rounding rules are never bypassed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('type', 32);
            // Lifecycle: draft | active | paused | archived. "scheduled" and "expired" are
            // derived from starts_at / ends_at at read time, so expiry is automatic and
            // never depends on a scheduler having run.
            $table->string('status', 24)->default('draft');
            $table->decimal('value', 19, 4)->nullable();
            $table->string('amount_basis', 8)->default('ttc');
            $table->json('conditions')->nullable();
            $table->string('conflict_mode', 24)->default('exclude_existing');
            $table->boolean('applies_to_all')->default(false);
            $table->json('channels')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('activated_at')->nullable();
            $table->json('appearance')->nullable();
            // Internal promotions are never pushed to WooCommerce unless explicitly enabled.
            $table->boolean('sync_to_woocommerce')->default(false);
            $table->unsignedBigInteger('duplicated_from_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'status', 'starts_at', 'ends_at'], 'promotions_live_lookup');
        });

        Schema::create('promotion_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('promotion_id')->constrained()->cascadeOnDelete();
            // product | variant | category | brand | store
            $table->string('target_type', 16);
            $table->unsignedBigInteger('target_id');
            $table->boolean('is_exclusion')->default(false);
            $table->timestamps();
            $table->unique(['promotion_id', 'target_type', 'target_id', 'is_exclusion'], 'promotion_targets_unique');
            $table->index(['organization_id', 'target_type', 'target_id'], 'promotion_targets_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_targets');
        Schema::dropIfExists('promotions');
    }
};
