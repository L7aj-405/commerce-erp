<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PUR-04 T01 (R-07..R-09, R-24): supplier consultations (RFQ) and immutable supplier quotations, purchase-order revisions,
 * a log of every sending, and procurement attachments.
 *
 * - supplier_consultation_sequences (CF-000001), supplier_consultations → lines + invited suppliers → supplier_quotations
 *   → lines. A recorded quotation is never updated except its status (Q-04-4: a correction supersedes it).
 * - purchase_order_revisions: frozen JSON snapshot + PDF sha256 per issued version (Q-04-2); purchase_orders.current_revision
 *   (0 = never issued, "non émis").
 * - purchase_order_lines.supplier_quotation_line_id: the quotation a converted line was priced from (price_source quotation).
 * - supplier_communications: every e-mail, WhatsApp link and download of a purchasing document.
 * - procurement_attachments: polymorphic (purchase order, consultation, supplier quotation, purchase request).
 *
 * All live-only (sandbox refuses or simulates); the two PO columns are mirrored on the sandbox tables (no FK there).
 * Every tenant reference is a composite (organization_id, id) RESTRICT foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_consultation_sequences', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->primary();
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();
            $table->foreign('organization_id', 'scons_seq_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('supplier_consultations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('store_id');
            $table->string('consultation_number', 32);
            $table->string('status', 16)->default('draft'); // draft | sent | closed | cancelled
            $table->char('currency_code', 3);
            $table->date('reply_by')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'scons_org_id_unique');
            $table->unique(['organization_id', 'consultation_number'], 'scons_number_unique');
            $table->index(['organization_id', 'store_id', 'status'], 'scons_store_status_idx');
            $table->foreign('organization_id', 'scons_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'store_id'], 'scons_store_fk')->references(['organization_id', 'id'])->on('stores')->restrictOnDelete();
            $table->foreign('created_by_user_id', 'scons_created_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('cancelled_by_user_id', 'scons_cancelled_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('supplier_consultation_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('supplier_consultation_id');
            $table->unsignedInteger('position')->default(1);
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 19, 4);
            $table->unsignedBigInteger('purchase_request_line_id')->nullable();
            $table->string('note', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'sconl_org_id_unique');
            $table->index(['organization_id', 'supplier_consultation_id'], 'sconl_consultation_idx');
            $table->foreign('organization_id', 'sconl_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'supplier_consultation_id'], 'sconl_consultation_fk')->references(['organization_id', 'id'])->on('supplier_consultations')->restrictOnDelete();
            $table->foreign(['organization_id', 'product_variant_id'], 'sconl_variant_fk')->references(['organization_id', 'id'])->on('product_variants')->restrictOnDelete();
            // purchase_request_line_id is a validated logical reference, deliberately without a foreign key: request line → order line →
            // quotation line → consultation line would otherwise close a cycle that blocks the data reset and the backup restore order.
            $table->index(['organization_id', 'purchase_request_line_id'], 'sconl_preq_line_idx');
        });

        Schema::create('supplier_consultation_suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('supplier_consultation_id');
            $table->unsignedBigInteger('supplier_id');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'scons_sup_org_id_unique');
            $table->unique(['organization_id', 'supplier_consultation_id', 'supplier_id'], 'scons_sup_unique');
            $table->foreign('organization_id', 'scons_sup_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'supplier_consultation_id'], 'scons_sup_consultation_fk')->references(['organization_id', 'id'])->on('supplier_consultations')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_id'], 'scons_sup_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
        });

        Schema::create('supplier_quotations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('supplier_consultation_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('status', 16)->default('recorded'); // recorded | accepted | rejected | expired | superseded
            $table->string('supplier_reference', 100)->nullable();
            $table->date('received_on');
            $table->date('valid_until')->nullable();
            $table->char('currency_code', 3);
            $table->unsignedInteger('lead_time_days')->nullable();
            $table->decimal('freight_ht', 19, 4)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('supersedes_quotation_id')->nullable();
            $table->unsignedBigInteger('recorded_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->string('rejection_reason', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'squo_org_id_unique');
            $table->index(['organization_id', 'supplier_consultation_id', 'supplier_id'], 'squo_consultation_supplier_idx');
            $table->foreign('organization_id', 'squo_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'supplier_consultation_id'], 'squo_consultation_fk')->references(['organization_id', 'id'])->on('supplier_consultations')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_id'], 'squo_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['organization_id', 'supersedes_quotation_id'], 'squo_supersedes_fk')->references(['organization_id', 'id'])->on('supplier_quotations')->restrictOnDelete();
            $table->foreign('recorded_by_user_id', 'squo_recorded_by_fk')->references('id')->on('users')->nullOnDelete();
            $table->foreign('decided_by_user_id', 'squo_decided_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('supplier_quotation_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('supplier_quotation_id');
            $table->unsignedBigInteger('supplier_consultation_line_id');
            $table->boolean('available')->default(true);
            $table->decimal('offered_quantity', 19, 4)->nullable();
            $table->decimal('unit_price', 19, 4)->nullable();
            $table->decimal('discount_rate', 9, 4)->default(0);
            $table->decimal('tax_rate', 9, 4)->nullable();
            $table->string('supplier_sku', 100)->nullable();
            $table->boolean('awarded')->default(false);
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'squol_org_id_unique');
            $table->unique(['organization_id', 'supplier_quotation_id', 'supplier_consultation_line_id'], 'squol_line_unique');
            $table->index(['organization_id', 'supplier_consultation_line_id'], 'squol_consultation_line_idx');
            $table->foreign('organization_id', 'squol_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'supplier_quotation_id'], 'squol_quotation_fk')->references(['organization_id', 'id'])->on('supplier_quotations')->restrictOnDelete();
            $table->foreign(['organization_id', 'supplier_consultation_line_id'], 'squol_consultation_line_fk')->references(['organization_id', 'id'])->on('supplier_consultation_lines')->restrictOnDelete();
        });

        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_quotation_line_id')->nullable();
            $table->foreign(['organization_id', 'supplier_quotation_line_id'], 'pol_squote_line_fk')
                ->references(['organization_id', 'id'])->on('supplier_quotation_lines')->restrictOnDelete();
        });
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->unsignedInteger('current_revision')->default(0));
        if (Schema::hasTable('sandbox_purchase_order_lines')) {
            Schema::table('sandbox_purchase_order_lines', fn (Blueprint $table) => $table->unsignedBigInteger('supplier_quotation_line_id')->nullable());
        }
        if (Schema::hasTable('sandbox_purchase_orders')) {
            Schema::table('sandbox_purchase_orders', fn (Blueprint $table) => $table->unsignedInteger('current_revision')->default(0));
        }

        Schema::create('purchase_order_revisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedInteger('revision_number');
            $table->json('snapshot');
            $table->char('content_sha256', 64);
            $table->char('pdf_sha256', 64)->nullable();
            $table->string('template_version', 16);
            $table->string('reason', 1000)->nullable();
            $table->timestamp('issued_at');
            $table->unsignedBigInteger('issued_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'id'], 'porev_org_id_unique');
            $table->unique(['purchase_order_id', 'revision_number'], 'porev_number_unique');
            $table->foreign('organization_id', 'porev_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'purchase_order_id'], 'porev_po_fk')->references(['organization_id', 'id'])->on('purchase_orders')->restrictOnDelete();
            $table->foreign('issued_by_user_id', 'porev_issued_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('supplier_communications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('channel', 16); // email | whatsapp_link | download
            $table->string('document_type', 32); // purchase_order | supplier_consultation
            $table->unsignedBigInteger('document_id');
            $table->unsignedInteger('revision_number')->nullable();
            $table->json('recipients')->nullable();
            $table->string('subject', 255)->nullable();
            $table->string('status', 16); // sent | failed | simulated | generated
            $table->string('failure_message', 1000)->nullable();
            $table->unsignedBigInteger('sent_by_user_id')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['organization_id', 'document_type', 'document_id'], 'scomm_document_idx');
            $table->index(['organization_id', 'supplier_id', 'occurred_at'], 'scomm_supplier_idx');
            $table->foreign('organization_id', 'scomm_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign(['organization_id', 'supplier_id'], 'scomm_supplier_fk')->references(['organization_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign('sent_by_user_id', 'scomm_sent_by_fk')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('procurement_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('attachable_type', 32); // purchase_order | supplier_consultation | supplier_quotation | purchase_request
            $table->unsignedBigInteger('attachable_id');
            $table->string('disk', 32);
            $table->string('storage_key', 255);
            $table->string('original_name', 255);
            $table->string('mime', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'attachable_type', 'attachable_id'], 'patt_attachable_idx');
            $table->unique(['organization_id', 'attachable_type', 'attachable_id', 'sha256'], 'patt_duplicate_unique');
            $table->foreign('organization_id', 'patt_org_fk')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('uploaded_by_user_id', 'patt_uploaded_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procurement_attachments');
        Schema::dropIfExists('supplier_communications');
        Schema::dropIfExists('purchase_order_revisions');
        if (Schema::hasTable('sandbox_purchase_orders') && Schema::hasColumn('sandbox_purchase_orders', 'current_revision')) {
            Schema::table('sandbox_purchase_orders', fn (Blueprint $table) => $table->dropColumn('current_revision'));
        }
        if (Schema::hasTable('sandbox_purchase_order_lines') && Schema::hasColumn('sandbox_purchase_order_lines', 'supplier_quotation_line_id')) {
            Schema::table('sandbox_purchase_order_lines', fn (Blueprint $table) => $table->dropColumn('supplier_quotation_line_id'));
        }
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn('current_revision'));
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->dropForeign('pol_squote_line_fk');
            $table->dropColumn('supplier_quotation_line_id');
        });
        Schema::dropIfExists('supplier_quotation_lines');
        Schema::dropIfExists('supplier_quotations');
        Schema::dropIfExists('supplier_consultation_suppliers');
        Schema::dropIfExists('supplier_consultation_lines');
        Schema::dropIfExists('supplier_consultations');
        Schema::dropIfExists('supplier_consultation_sequences');
    }
};
