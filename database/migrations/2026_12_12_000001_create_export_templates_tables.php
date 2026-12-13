<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Export Studio personal settings. Additive. Both tables hold presentation choices only (columns, layout), owned by one
 * member within one organization; no business data and nothing another table refers to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('export_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('report_key', 40);
            $table->string('format', 4);
            $table->string('name', 80);
            $table->json('config');
            $table->timestamps();
            $table->unique(['organization_id', 'user_id', 'report_key', 'format', 'name'], 'export_templates_owner_name_unique');
        });
        Schema::create('export_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('report_key', 40);
            $table->string('format', 4);
            $table->json('config');
            $table->timestamps();
            $table->unique(['organization_id', 'user_id', 'report_key', 'format'], 'export_preferences_owner_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('export_preferences');
        Schema::dropIfExists('export_templates');
    }
};
