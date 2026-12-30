<?php

namespace App\Services\Exports;

use App\Models\Organization;
use App\Models\User;

/** The one list of exportable reports. */
final class ExportReportRegistry
{
    private const REPORTS = [
        'collections' => Reports\CollectionsReport::class,
        'collection_movements' => Reports\CollectionMovementsReport::class,
        'invoices' => Reports\InvoicesReport::class,
        'unbilled_orders' => Reports\UnbilledOrdersReport::class,
        'receivables_aging' => Reports\ReceivablesAgingReport::class,
        'supplier_balances' => Reports\SupplierBalancesReport::class,
        'supplier_obligations' => Reports\SupplierObligationsReport::class,
        'disbursements' => Reports\DisbursementsReport::class,
        'account_movements' => Reports\AccountMovementsReport::class,
        'inventory_stock' => Reports\InventoryStockReport::class,
        'inventory_movements' => Reports\InventoryMovementsReport::class,
        'inventory_condition_ledger' => Reports\InventoryConditionLedgerReport::class,
        'inventory_valuation' => Reports\InventoryValuationReport::class,
        'inventory_valuation_entries' => Reports\InventoryValuationEntriesReport::class,
        'purchase_price_differences' => Reports\PurchasePriceDifferencesReport::class,
        'supplier_returns' => Reports\SupplierReturnsReport::class,
        'supplier_credit_notes' => Reports\SupplierCreditNotesReport::class,
        'purchase_journal' => Reports\PurchaseJournalReport::class,
        'purchase_vat' => Reports\PurchaseVatReport::class,
        'supplier_ledger' => Reports\SupplierLedgerReport::class,
        'supplier_invoices' => Reports\SupplierInvoicesReport::class,
        'supplier_installment_plans' => Reports\SupplierInstallmentPlansReport::class,
        'supplier_aging' => Reports\SupplierAgingExportReport::class,
        'inventory_as_of' => Reports\InventoryAsOfReport::class,
        'inventory_period_reconciliation' => Reports\InventoryPeriodReconciliationReport::class,
        'inventory_annual_comparison' => Reports\InventoryAnnualComparisonReport::class,
        'inventory_period_snapshot' => Reports\InventoryPeriodSnapshotReport::class,
        'inventory_count_variances' => Reports\InventoryCountVariancesReport::class,
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::REPORTS);
    }

    /** 404 for an unknown report, 403 for a member who may not export it. */
    public function forMember(string $key, User $user, Organization $organization): ExportReport
    {
        abort_unless(isset(self::REPORTS[$key]), 404);
        $report = app(self::REPORTS[$key]);
        abort_unless($report->allows($user, $organization), 403);

        return $report;
    }
}
