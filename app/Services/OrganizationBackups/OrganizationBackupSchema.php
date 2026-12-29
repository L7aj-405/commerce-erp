<?php

namespace App\Services\OrganizationBackups;

use Illuminate\Support\Facades\Schema;

class OrganizationBackupSchema
{
    /**
     * Explicit business-data restore allowlist. Authorization, security
     * configuration, audit history, queues and backup metadata are excluded
     * deliberately and are never inferred from the database schema.
     *
     * @var list<string>
     */
    private const RESTORABLE_TABLES = [
        'organizations', 'stores',
        'brands', 'categories', 'units_of_measure', 'tax_rates', 'products', 'product_variants', 'product_channel_identifiers',
        'warehouses', 'inventory_balances', 'inventory_movements', 'inventory_reservations',
        'customers', 'sales_order_sequences', 'sales_orders', 'sales_order_lines', 'sales_order_inventory_allocations', 'sales_order_addenda', 'sales_order_revisions', 'fulfillments', 'fulfillment_items', 'fulfillment_attachments', 'fulfillment_customer_notifications',
        'financial_accounts', 'financial_account_opening_positions', 'payment_sequences', 'payments', 'payment_allocations', 'payment_refund_sequences', 'payment_refunds', 'payment_corrections',
        'finance_expected_collections', 'finance_expected_collection_matches',
        'invoice_sequences', 'invoice_families', 'invoices', 'invoice_lines', 'delivery_note_sequences', 'delivery_notes', 'delivery_note_lines',
        'quotation_sequences', 'non_stock_items', 'quotations', 'quotation_lines',
        'stock_transfer_sequences', 'stock_transfers', 'stock_transfer_lines',
        'transfer_request_sequences', 'transfer_requests', 'transfer_request_lines',
        'warehouse_replenishment_settings', 'warehouse_replenishment_overrides',
        'suppliers', 'product_suppliers', 'product_variant_suppliers', 'quotation_supplier_availability_requests', 'procurement_sequences', 'sales_order_procurements',
        // PUR-04: consultations and quotations before purchase-order lines (pol.supplier_quotation_line_id); the consultation line → request line
        // reference has no foreign key, so the order stays linear (no cycle).
        'supplier_consultation_sequences', 'supplier_consultations', 'supplier_consultation_lines', 'supplier_consultation_suppliers', 'supplier_quotations', 'supplier_quotation_lines',
        'purchase_order_sequences', 'purchase_orders', 'purchase_order_lines',
        // PUR-05: goods receipts before the per-line receipts (and the condition rows, further down) that point at their lines.
        'goods_receipt_sequences', 'goods_receipts', 'purchase_substitutions', 'goods_receipt_lines', 'procurement_receipts', 'out_of_stock_articles',
        'inventory_replenishment_rules', 'purchase_request_sequences', 'purchase_requests', 'purchase_request_lines',
        'purchase_order_revisions', 'supplier_communications', 'procurement_attachments',
        'finance_obligation_sequences', 'finance_outgoing_payment_sequences', 'finance_recurring_template_sequences', 'finance_supplier_plan_sequences', 'finance_instrument_sequences',
        'finance_recurring_obligation_templates', 'finance_supplier_installment_plans', 'finance_obligations', 'finance_outgoing_payments', 'finance_outgoing_payment_allocations', 'finance_payment_instruments',
        'supplier_invoice_sequences', 'supplier_invoices', 'supplier_invoice_lines', 'supplier_invoice_installments', 'supplier_invoice_attachments',
        // PUR-07: returns after the receipt lines and movements; credit notes after invoices and obligations; both before the
        // valuation entries (below) and condition rows (further down) that point at their lines.
        'supplier_return_sequences', 'supplier_returns', 'supplier_return_lines',
        'supplier_credit_note_sequences', 'supplier_credit_notes', 'supplier_credit_note_lines', 'supplier_credit_allocations',
        // PUR-06: valuation after the movements, purchase-order lines and invoice lines its entries point at.
        'inventory_opening_valuation_sequences', 'inventory_opening_valuations', 'inventory_opening_valuation_lines', 'inventory_cost_states', 'inventory_valuation_entries',
        // INV-01: count sessions after the movements their posted lines point at; INV-02: closings and their snapshots.
        'inventory_count_sequences', 'inventory_count_sessions', 'inventory_count_lines', 'inventory_count_entries', 'inventory_count_approvals',
        'inventory_period_locks', 'inventory_period_closures', 'inventory_period_snapshots',
        'finance_month_reviews',
        'product_imports', 'product_import_rows',
        'woocommerce_sync_runs', 'woocommerce_category_mappings', 'woocommerce_stock_tasks',
        'customer_return_sequences', 'customer_returns', 'customer_return_lines', 'credit_note_sequences', 'credit_notes', 'credit_note_lines',
        'invoice_line_sources', 'invoice_settlements', 'inventory_condition_movements',
        'customer_exchange_sequences', 'customer_exchanges', 'customer_exchange_payments',
        'organization_document_stamps', 'document_stamp_appositions', 'organization_contacts', 'follow_up_recurring_rules', 'follow_up_templates', 'follow_ups', 'attention_items',
        'commission_rule_sets', 'commission_rule_tiers', 'commission_entries',
    ];

    /** @return list<string> */
    public function tenantTables(): array
    {
        return collect(self::RESTORABLE_TABLES)
            ->filter(fn (string $table) => Schema::hasTable($table))
            ->filter(fn (string $table) => $table === 'organizations' || Schema::hasColumn($table, 'organization_id'))
            ->values()
            ->all();
    }

    public function isRestorableTable(string $table): bool
    {
        return in_array($table, self::RESTORABLE_TABLES, true) && Schema::hasTable($table);
    }

    public function isKnownTenantTable(string $table): bool
    {
        return Schema::hasTable($table)
            && ($table === 'organizations' || Schema::hasColumn($table, 'organization_id'));
    }

    /** @param list<string> $columns */
    public function hasOnlyKnownColumns(string $table, array $columns): bool
    {
        if (! $this->isKnownTenantTable($table)) {
            return false;
        }

        return array_diff($columns, $this->columns($table)) === [];
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        return Schema::getColumnListing($table);
    }

    public function hasOrganizationColumn(string $table): bool
    {
        return Schema::hasColumn($table, 'organization_id');
    }

    public function isSensitiveColumn(string $column): bool
    {
        $column = strtolower($column);

        return str_contains($column, 'password')
            || str_contains($column, 'secret')
            || str_contains($column, 'token')
            || str_contains($column, 'api_key')
            || str_contains($column, 'consumer_key')
            || str_contains($column, 'consumer_secret')
            || str_contains($column, 'access_key')
            || str_contains($column, 'private_key');
    }
}
