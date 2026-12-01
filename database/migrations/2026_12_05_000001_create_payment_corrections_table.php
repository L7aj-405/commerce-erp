<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The explicit link between a mis-keyed payment (reversed) and the payment that replaced it.
 * Additive: no existing row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_corrections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('original_payment_id');
            $table->unsignedBigInteger('replacement_payment_id');
            $table->uuid('operation_id');
            $table->text('reason');
            // What happened to the related invoices at correction time.
            $table->json('document_effects');
            $table->foreignId('corrected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            // A payment is replaced once; a later correction applies to its replacement.
            $table->unique(['organization_id', 'original_payment_id'], 'pay_corr_original_uq');
            $table->unique(['organization_id', 'replacement_payment_id'], 'pay_corr_replacement_uq');
            $table->unique(['organization_id', 'operation_id'], 'pay_corr_operation_uq');
            $table->foreign('organization_id', 'pay_corr_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'store_id'], 'pay_corr_store_fk')
                ->references(['organization_id', 'id'])->on('stores')->restrictOnDelete();
            $table->foreign(['organization_id', 'original_payment_id'], 'pay_corr_original_fk')
                ->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
            $table->foreign(['organization_id', 'replacement_payment_id'], 'pay_corr_replacement_fk')
                ->references(['organization_id', 'id'])->on('payments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Corrections are accounting history: never dropped while any exists.
        if (Schema::hasTable('payment_corrections') && DB::table('payment_corrections')->exists()) {
            throw new RuntimeException('payment_corrections holds accounting history; roll the code back and keep the table.');
        }
        Schema::dropIfExists('payment_corrections');
    }
};
