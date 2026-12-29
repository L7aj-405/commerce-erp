<?php

namespace App\Services\OrganizationDataReset;

class OrganizationDataResetBundleRegistry
{
    /** @return list<OrganizationDataResetOperation> */
    public function operationsFor(OrganizationDataResetScope $requestedScope): array
    {
        $operations = [];
        foreach ($requestedScope->expanded() as $scope) {
            foreach ($this->bundle($scope) as $operation) {
                if ($requestedScope === OrganizationDataResetScope::FullOrganization
                    && str_starts_with($operation->action, 'delete_sales_')) {
                    // The Full reset includes Catalog & Stock, whose broader
                    // operations already remove these rows. Avoid overlapping
                    // selective operations and affected-count drift.
                    continue;
                }
                $identity = implode('|', [$operation->table, $operation->action, $operation->column ?? '']);
                $operations[$identity] ??= $operation;
            }
        }

        if ($requestedScope === OrganizationDataResetScope::FullOrganization) {
            $operation = new OrganizationDataResetOperation(
                'full_organization.unlink_recurring_template_supplier',
                OrganizationDataResetScope::FullOrganization,
                'finance_recurring_obligation_templates',
                OrganizationDataResetOperation::SET_NULL,
                'supplier_id',
            );
            $operations[implode('|', [$operation->table, $operation->action, $operation->column])] = $operation;
        }

        return array_values($operations);
    }

    /** @return list<OrganizationDataResetOperation> */
    private function bundle(OrganizationDataResetScope $scope): array
    {
        return match ($scope) {
            OrganizationDataResetScope::SalesAndDocuments => array_merge($this->tables($scope, [
                'finance_expected_collection_matches',
                'document_stamp_appositions',
                // REGRESSION-FIX-01: the valuation ledger, cost states, counts, periods and opening valuations are
                // inventory records, not sales documents: this scope keeps them (like the balances it keeps) and only
                // unlinks the movements and purchase-order lines it removes (operations below). Movements inside a
                // closed inventory period block the plan (OrganizationDataResetPlanner).
                'invoice_settlements', 'invoice_line_sources', 'inventory_condition_movements',
                'payment_corrections', 'payment_refunds', 'payment_allocations',
                'credit_note_lines', 'credit_notes',
                'customer_exchange_payments', 'customer_exchanges',
                'customer_return_lines', 'customer_returns',
                'finance_expected_collections', 'payments', 'commission_entries',
                'delivery_note_lines', 'delivery_notes',
                'invoice_lines', 'invoices', 'invoice_families',
                'quotation_supplier_availability_requests',
                'quotation_lines', 'quotations',
                'out_of_stock_articles',
                'procurement_attachments', 'supplier_communications', 'purchase_order_revisions',
                'supplier_quotation_lines', 'supplier_quotations', 'supplier_consultation_suppliers', 'supplier_consultation_lines', 'supplier_consultations',
                'purchase_request_lines', 'purchase_requests', 'inventory_replenishment_rules',
                // PUR-07: supplier returns go with the goods receipts (credit notes, like supplier invoices, do not).
                'supplier_return_lines', 'supplier_returns',
                'procurement_receipts', 'goods_receipt_lines', 'purchase_substitutions', 'goods_receipts', 'purchase_order_lines', 'purchase_orders',
                'sales_order_procurements',
                'fulfillment_customer_notifications', 'fulfillment_attachments', 'fulfillment_items', 'fulfillments',
                'sales_order_revisions', 'sales_order_addenda',
                'sales_order_lines', 'sales_orders',
            ], [
                ['invoices.unlink_correction', 'invoices', 'corrected_invoice_id'],
                ['quotations.unlink_revision_root', 'quotations', 'root_quotation_id'],
                ['quotations.unlink_revision_parent', 'quotations', 'revised_from_quotation_id'],
                ['sales_orders.unlink_current_revision', 'sales_orders', 'current_revision_id'],
                // Follow-ups are work items, not sales documents: they survive
                // the reset and only lose the quotation link.
                ['follow_ups.unlink_quotation', 'follow_ups', 'quotation_id'],
                ['follow_ups.unlink_invoice', 'follow_ups', 'invoice_id'],
                ['follow_ups.unlink_sales_order', 'follow_ups', 'sales_order_id'],
                // A quotation-linked recurring rule that loses its quotation pauses at its next generation.
                ['follow_up_rules.unlink_quotation', 'follow_up_recurring_rules', 'quotation_id'],
                // PUR-04: quotation lines are deleted before the purchase-order lines that reference them.
                ['purchase_order_lines.unlink_supplier_quotation_line', 'purchase_order_lines', 'supplier_quotation_line_id'],
                ['supplier_quotations.unlink_supersedes', 'supplier_quotations', 'supersedes_quotation_id'],
                // REGRESSION-FIX-01: valuation is kept with the stock ledger (as in Suppliers & Purchasing); it only
                // loses its purchase-order line. Its reversal links are untouched: no valuation entry is deleted here.
                ['inventory_valuation_entries.unlink_purchase_order_line', 'inventory_valuation_entries', 'purchase_order_line_id'],
            ]), [
                // REGRESSION-FIX-01: only the entries whose movement this scope removes lose that movement link.
                new OrganizationDataResetOperation('sales_and_documents.unlink_valuation_movements', $scope, 'inventory_valuation_entries', OrganizationDataResetOperation::UNLINK_SALES_VALUATION_MOVEMENTS, 'inventory_movement_id'),
                // Attention about deleted quotations / orders / invoices is meaningless history: removed with them.
                new OrganizationDataResetOperation('attention.document_items', $scope, 'attention_items', OrganizationDataResetOperation::DELETE_DOCUMENT_ATTENTION),
                new OrganizationDataResetOperation('sales_and_documents.woocommerce_stock_tasks', $scope, 'woocommerce_stock_tasks', OrganizationDataResetOperation::DELETE_SALES_WOOCOMMERCE_STOCK_TASKS),
                new OrganizationDataResetOperation('sales_and_documents.stock_transfer_lines', $scope, 'stock_transfer_lines', OrganizationDataResetOperation::DELETE_SALES_STOCK_TRANSFER_LINES),
                new OrganizationDataResetOperation('sales_and_documents.transfer_request_lines', $scope, 'transfer_request_lines', OrganizationDataResetOperation::DELETE_SALES_TRANSFER_REQUEST_LINES),
                new OrganizationDataResetOperation('sales_and_documents.inventory_movements', $scope, 'inventory_movements', OrganizationDataResetOperation::DELETE_SALES_INVENTORY_MOVEMENTS),
                new OrganizationDataResetOperation('sales_and_documents.inventory_reservations', $scope, 'inventory_reservations', OrganizationDataResetOperation::DELETE_SALES_RESERVATION_GRAPH),
                new OrganizationDataResetOperation('sales_and_documents.transfer_graph', $scope, 'transfer_requests', OrganizationDataResetOperation::DELETE_SALES_TRANSFER_GRAPH),
            ]),
            OrganizationDataResetScope::TransactionalFinance => $this->tables($scope, [
                'finance_expected_collection_matches',
                'customer_exchange_payments',
                'payment_corrections', 'payment_refunds', 'payment_allocations',
                'finance_expected_collections',
                'finance_payment_instruments',
                'finance_outgoing_payment_allocations',
                // PUR-07: credit allocations before the obligations; credit notes before the supplier invoices they correct.
                'supplier_credit_allocations', 'supplier_credit_note_lines', 'supplier_credit_notes',
                'payments', 'finance_outgoing_payments',
                'finance_obligations', 'finance_supplier_installment_plans',
                // Supplier invoices: obligations (which will reference installments) are removed first;
                // approved invoices are fiscal documents and block the plan (FiscalDocumentProtection).
                'supplier_invoice_attachments', 'supplier_invoice_installments', 'supplier_invoice_lines', 'supplier_invoices',
                'financial_account_opening_positions',
                'finance_month_reviews', 'commission_entries',
            ], [
                // PUR-06: valuation entries are kept with the stock ledger; they only lose their invoice line.
                ['inventory_valuation_entries.unlink_supplier_invoice_line', 'inventory_valuation_entries', 'supplier_invoice_line_id'],
                // PUR-07: and their credit-note line.
                ['inventory_valuation_entries.unlink_supplier_credit_note_line', 'inventory_valuation_entries', 'supplier_credit_note_line_id'],
            ]),
            OrganizationDataResetScope::CatalogAndStock => $this->tables($scope, [
                'woocommerce_stock_tasks', 'woocommerce_category_mappings',
                'product_channel_identifiers', 'woocommerce_sync_runs',
                'product_import_rows', 'product_imports',
                'product_cost_import_rows', 'product_cost_imports',
                'transfer_request_lines', 'transfer_requests',
                'stock_transfer_lines',
                'out_of_stock_articles',
                'sales_order_inventory_allocations',
                // INV-01/INV-02: count lines point at movements; period snapshots at variants and warehouses.
                // Count numbering (inventory_count_sequences) is preserved and verified like every other sequence.
                'inventory_count_approvals', 'inventory_count_entries', 'inventory_count_lines', 'inventory_count_sessions',
                'inventory_period_snapshots', 'inventory_period_closures', 'inventory_period_locks',
                'inventory_valuation_entries', 'inventory_cost_states', 'inventory_opening_valuation_lines', 'inventory_opening_valuations',
                'inventory_reservations', 'inventory_movements',
                'stock_transfers', 'inventory_balances',
                'warehouse_replenishment_overrides', 'warehouse_replenishment_settings',
                'quotation_supplier_availability_requests', 'product_suppliers', 'product_variant_suppliers',
                'non_stock_items', 'product_variants', 'products',
                'categories', 'brands',
            ], [
                ['categories.unlink_parent', 'categories', 'parent_id'],
                ['inventory_valuation_entries.unlink_reverses', 'inventory_valuation_entries', 'reverses_entry_id'],
            ]),
            OrganizationDataResetScope::Customers => [
                new OrganizationDataResetOperation('contacts.unlink_customer', $scope, 'organization_contacts', OrganizationDataResetOperation::SET_NULL, 'customer_id'),
                new OrganizationDataResetOperation('follow_ups.unlink_customer', $scope, 'follow_ups', OrganizationDataResetOperation::SET_NULL, 'customer_id'),
                new OrganizationDataResetOperation('follow_up_rules.unlink_customer', $scope, 'follow_up_recurring_rules', OrganizationDataResetOperation::SET_NULL, 'customer_id'),
                new OrganizationDataResetOperation('attention.unlink_customer', $scope, 'attention_items', OrganizationDataResetOperation::SET_NULL, 'customer_id'),
                new OrganizationDataResetOperation('customers.delete', $scope, 'customers'),
            ],
            OrganizationDataResetScope::SuppliersAndPurchasing => array_merge(
                $this->tables($scope, [
                    'quotation_supplier_availability_requests', 'product_suppliers', 'product_variant_suppliers',
                    'procurement_attachments', 'supplier_communications', 'purchase_order_revisions',
                    'supplier_quotation_lines', 'supplier_quotations', 'supplier_consultation_suppliers', 'supplier_consultation_lines', 'supplier_consultations',
                    'purchase_request_lines', 'purchase_requests', 'inventory_replenishment_rules',
                    'supplier_return_lines', 'supplier_returns',
                    'procurement_receipts', 'goods_receipt_lines', 'purchase_substitutions', 'goods_receipts', 'purchase_order_lines', 'purchase_orders',
                    'sales_order_procurements',
                ], [
                    ['purchase_order_lines.unlink_supplier_quotation_line', 'purchase_order_lines', 'supplier_quotation_line_id'],
                    ['supplier_quotations.unlink_supersedes', 'supplier_quotations', 'supersedes_quotation_id'],
                ]),
                [
                    // PUR-05: condition stock is kept by this scope (like the stock ledger); it only loses its goods-receipt line.
                    new OrganizationDataResetOperation('inventory_condition_movements.unlink_goods_receipt_line', $scope, 'inventory_condition_movements', OrganizationDataResetOperation::SET_NULL, 'goods_receipt_line_id'),
                    // PUR-07: and its supplier-return line.
                    new OrganizationDataResetOperation('inventory_condition_movements.unlink_supplier_return_line', $scope, 'inventory_condition_movements', OrganizationDataResetOperation::SET_NULL, 'supplier_return_line_id'),
                    // PUR-06: valuation is kept with the stock ledger; it only loses its purchase-order line.
                    new OrganizationDataResetOperation('inventory_valuation_entries.unlink_purchase_order_line', $scope, 'inventory_valuation_entries', OrganizationDataResetOperation::SET_NULL, 'purchase_order_line_id'),
                    new OrganizationDataResetOperation('contacts.unlink_supplier', $scope, 'organization_contacts', OrganizationDataResetOperation::SET_NULL, 'supplier_id'),
                    new OrganizationDataResetOperation('suppliers.delete', $scope, 'suppliers'),
                ],
            ),
            OrganizationDataResetScope::UsersAndAccess => [
                new OrganizationDataResetOperation('access.active_context', $scope, 'users', OrganizationDataResetOperation::CLEAR_NON_OWNER_ACTIVE_CONTEXT),
                // Open work of removed members becomes "Unassigned" (never deleted);
                // completed/cancelled history keeps its assignee.
                new OrganizationDataResetOperation('follow_ups.unassign_removed_members', $scope, 'follow_ups', OrganizationDataResetOperation::UNASSIGN_NON_OWNER_FOLLOW_UPS),
                // Their recurring rules become Unassigned and stop generating (paused) until a manager acts.
                new OrganizationDataResetOperation('follow_up_rules.unassign_removed_members', $scope, 'follow_up_recurring_rules', OrganizationDataResetOperation::UNASSIGN_NON_OWNER_RECURRING_RULES),
                // Active attention owned by removed members becomes unassigned; the next scan re-applies the fallback.
                new OrganizationDataResetOperation('attention.unassign_removed_members', $scope, 'attention_items', OrganizationDataResetOperation::UNASSIGN_NON_OWNER_ATTENTION),
                new OrganizationDataResetOperation('access.store_memberships', $scope, 'store_memberships', OrganizationDataResetOperation::DELETE_NON_OWNER_STORE_MEMBERSHIPS),
                new OrganizationDataResetOperation('access.invitations', $scope, 'user_invitations'),
                new OrganizationDataResetOperation('access.memberships', $scope, 'organization_memberships', OrganizationDataResetOperation::DELETE_NON_OWNER_MEMBERSHIPS),
                new OrganizationDataResetOperation('access.custom_role_permissions', $scope, 'role_permission', OrganizationDataResetOperation::DELETE_CUSTOM_ROLE_PERMISSIONS),
                new OrganizationDataResetOperation('access.custom_roles', $scope, 'roles', OrganizationDataResetOperation::DELETE_CUSTOM_ROLES),
            ],
            OrganizationDataResetScope::FullOrganization => [],
        };
    }

    /**
     * @param  list<string>  $tables
     * @param  list<array{0:string,1:string,2:string}>  $preUpdates
     * @return list<OrganizationDataResetOperation>
     */
    private function tables(OrganizationDataResetScope $scope, array $tables, array $preUpdates = []): array
    {
        return array_merge(array_map(
            fn (array $definition) => new OrganizationDataResetOperation(
                $definition[0], $scope, $definition[1], OrganizationDataResetOperation::SET_NULL, $definition[2],
            ),
            $preUpdates,
        ), array_map(
            fn (string $table) => new OrganizationDataResetOperation($scope->value.'.'.$table, $scope, $table),
            $tables,
        ));
    }
}
