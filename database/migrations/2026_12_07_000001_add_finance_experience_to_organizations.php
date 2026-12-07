<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UX-R12: the organization's Finance « niveau de fonctionnalités » (display only).
 *
 * Additive, no backfill: NULL means « not configured » and shows the complete experience, for existing AND new
 * organizations. Typed columns (like the Phase 1 policy columns) rather than keys of organizations.settings, so no
 * settings writer can erase them. Rolling back drops the two preferences and touches no financial record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('finance_experience_profile', 16)->nullable();
            $table->json('finance_experience_config')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['finance_experience_profile', 'finance_experience_config']);
        });
    }
};
