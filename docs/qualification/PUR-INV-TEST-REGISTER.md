# PUR & INV — Test command register (owner-executed)

Working directory: `C:\Users\toshiba\Project dev\Work Laravel\claude\commerce-erp`, branch
`feat/procurement-inventory-lifecycle`. PHP: `C:\laragon\bin\php\php-8.4.12-nts-Win32-vs17-x64\php.exe` (abbreviated `php`).
Prerequisites: `composer install`, `npm ci`; MySQL tests need the local `commerce_erp_dev_test` database (phpunit.mysql.xml).
Run in this order; stop at the first failure and send the output.

## 0. Formatting and static checks
```powershell
vendor/bin/pint --test --dirty
```

## PUR-02 (filled as tasks land)
| Task | Command | Expected |
|---|---|---|
| T01 | `php artisan migrate --pretend` then (after DB backup) `php artisan migrate` | 2 migrations, additive only |
| T06 | `php vendor/bin/phpunit tests/Unit/Architecture/InventoryBalanceLockOrderTest.php tests/Feature/Inventory/InventoryBalanceLockerLockManyTest.php` | green |
| T10 | `php vendor/bin/phpunit tests/Feature/Inventory/InventoryStockQueryTest.php` | green (also check on MySQL: ROUND/CAST) |
| T12/T21 | `php vendor/bin/phpunit tests/Feature/Inventory/InventoryIntegrityPur02Test.php tests/Feature/Inventory/InventoryIntegrityEngineTest.php` | green |
| T15/T17 | `php vendor/bin/phpunit tests/Feature/Quotations/QuotationConversionTest.php tests/Feature/Quotations/QuotationSupplierSourcingTest.php tests/Feature/Procurement/PosCartSupplierRequestInboxTest.php tests/Feature/Procurement/SupplierRecommendationTest.php` | green |
| T02 | `php vendor/bin/phpunit tests/Feature/Procurement/PurchaseOrderPricingTest.php tests/Feature/Procurement/SalesOrderProcurementRequirementTest.php tests/Feature/Mcp/McpPurchasingToolsTest.php tests/Feature/Procurement/SupplierCatalogTest.php` | green |
| T03 | `php vendor/bin/phpunit tests/Feature/Procurement/ProcurementSupplierChangePur02Test.php tests/Feature/Procurement/SupplierProcurementTest.php` | green |
| T04/T05 | `php vendor/bin/phpunit tests/Feature/Procurement/PurchaseOrderCloseAndCancelPur02Test.php tests/Feature/Procurement/SalesOrderProcurementReceiptTest.php tests/Feature/Procurement/SalesOrderProcurementRequirementTest.php tests/Feature/Mcp` | green |
| T09 | `php vendor/bin/phpunit tests/Feature/Finance/FinanceObligationGuardsPur02Test.php tests/Feature/Finance/FinanceSupplierInstallmentInstrumentTest.php tests/Feature/Finance/FinanceMonthlyObligationTest.php tests/Feature/Finance/FinanceClosedPeriodTest.php` | green |
| T16 | `node --experimental-strip-types --test tests/Frontend/confirm-failure.test.ts` | 2 passing |
| T07/T22 | `php vendor/bin/phpunit tests/Feature/Finance/SupplierInvoiceApprovalPur02Test.php tests/Feature/Finance/SupplierInvoiceApprovalTest.php tests/Feature/Finance/FinanceReconcileSupplierInvoiceTest.php` | green |
| T08 | `php vendor/bin/phpunit tests/Feature/Finance/FinanceOutgoingPaymentPur02Test.php tests/Feature/Finance/FinanceOutgoingPaymentHttpTest.php tests/Feature/Finance/FinanceOutgoingPaymentReversalHttpTest.php` | green |
| T18 | `php vendor/bin/phpunit tests/Feature/Procurement/ProcurementPlanningPur02Test.php tests/Feature/Procurement/SalesOrderProcurementRequirementTest.php` | green |
| diagnostics | `php vendor/bin/phpunit tests/Feature/Procurement/DiagnoseProcurementFinanceCommandTest.php`; on the local DB (read-only): `php artisan pur:diagnose --organization=<id>` and `php artisan pur:diagnose --organization=<id> --requirement=APV-000001 --sales-order=SO-000007` | exit 0; owner reviews R-11..R-14 |
| T19 | `php vendor/bin/phpunit tests/Feature/Finance/FinancePaymentMethodPur02Test.php tests/Feature/Finance/FinanceMonthlyBackupTest.php tests/Feature/Finance/FinanceTreasuryForecastTest.php tests/Feature/Finance/FinanceSupplierInstallmentInstrumentTest.php tests/Unit/Architecture` then `php vendor/bin/phpunit tests/Feature/Finance` (fixture accounts must accept the methods they pay with) | green |
| T13 | `node --experimental-strip-types --test tests/Frontend/purchase-order-pricing.test.ts` (or `npm run test:frontend`) | green |
| T20 | `php vendor/bin/phpunit tests/Feature/Finance/FinancePayablesDisplayPur02Test.php tests/Feature/Finance/FinanceSupplierInstallmentInstrumentTest.php tests/Feature/Finance/FinanceMonthlySituationPageTest.php tests/Feature/Finance/FinanceMonthlyBackupTest.php` | green |
| T11 | `php vendor/bin/phpunit tests/Feature/Procurement/LegacyEndpointsRemovedPur02Test.php tests/Feature/Procurement/PosSupplierProcurementTest.php tests/Feature/Inventory tests/Feature/Sales/SalesAuthorizationTest.php tests/Feature/Sandbox tests/Feature/Security/TenantRedTeam/InventoryTenantAttackTest.php` | green |
| T14 | `php vendor/bin/phpunit tests/Unit/Architecture`; MySQL: `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/Procurement/LockOrderPur02Test.php` (skipped on SQLite) | green / 6 MySQL tests |
| frontend (T10/T17/T21) | `npx vitest run tests/Frontend/return-inspection.test.ts tests/Frontend/sourcing-remaining.test.ts` | green |

## PUR-03
| Task | Command | Expected |
|---|---|---|
| T01/T06 | `php artisan migrate --pretend` then (after DB backup) `php artisan migrate` | 4 migrations `2026_12_27_000001..4`, additive (2 schema, 2 permission provisioning) |
| T01 | `php vendor/bin/phpunit tests/Feature/Procurement/PurchaseOrderDemandSchemaPur03Test.php tests/Feature/DataReset tests/Feature/Backup tests/Feature/Sandbox` | green (registries cover the new tables) |
| T07 | `php vendor/bin/phpunit tests/Feature/Settings/PurchasingPoliciesPur03Test.php tests/Feature/Finance/SupplierInvoiceApprovalTest.php` | green |
| T02 | `php vendor/bin/phpunit tests/Feature/Procurement/IndependentPurchaseOrderPur03Test.php tests/Feature/Procurement/PurchaseOrderPricingTest.php` | green |
| T03 | `php vendor/bin/phpunit tests/Feature/Procurement/PurchaseOrderApprovalPur03Test.php tests/Feature/Procurement/SalesOrderProcurementRequirementTest.php tests/Feature/Procurement/SalesOrderProcurementReceiptTest.php` | green |
| T04/T08 | `php vendor/bin/phpunit tests/Feature/Procurement/StockPurchaseReceiptPur03Test.php tests/Feature/Procurement/MultiSupplierDerivationPur03Test.php tests/Feature/Procurement/ProcurementPlanningPur02Test.php` | green |
| T05 | `php vendor/bin/phpunit tests/Feature/Procurement/ReplenishmentPur03Test.php` | green |
| T06 | `php vendor/bin/phpunit tests/Feature/Procurement/PurchasingStoreScopePur03Test.php tests/Feature/Procurement` | green |
| T09 | `php vendor/bin/phpunit tests/Feature/Procurement/IncomingQuantitiesPur03Test.php tests/Feature/Inventory/InventoryStockQueryTest.php tests/Feature/Exports tests/Feature/Mcp/McpPurchasingToolsTest.php tests/Feature/Mcp` | green |
| T10 | `php vendor/bin/phpunit tests/Unit/Architecture/PurchasingLockOrderPur03Test.php tests/Unit/Architecture` | green |
| UI | `$env:UPDATE_NAV_MANIFEST=1; npm run test:frontend; Remove-Item Env:UPDATE_NAV_MANIFEST` (regenerates `tests/Fixtures/navigation-manifest.json`, two new purchasing entries: review and commit), then `npm run test:frontend`, `npx tsc --noEmit`, `npm run build` | green |
| full PUR-03 MySQL | `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter Pur03` | green |

## PUR-04
| Task | Command | Expected |
|---|---|---|
| T01 | `php artisan migrate --pretend` then (after DB backup) `php artisan migrate` | migrations `2026_12_28_000001/2`, additive |
| T01 | `php vendor/bin/phpunit tests/Feature/DataReset tests/Feature/Backup tests/Feature/Sandbox` | green (registries cover the new tables) |
| T02/T03 | `php vendor/bin/phpunit tests/Feature/Procurement/SupplierConsultationPur04Test.php tests/Feature/Procurement/IndependentPurchaseOrderPur03Test.php` | green |
| T04 | `php vendor/bin/phpunit tests/Feature/Procurement/PurchaseOrderRevisionPur04Test.php tests/Feature/Documents` | green; check older tests counting audit rows after placement |
| T05 | `php vendor/bin/phpunit tests/Feature/Procurement/PurchasingDocumentSendingPur04Test.php tests/Feature/Procurement/PurchaseOrderApprovalPur03Test.php tests/Feature/Procurement/ReplenishmentPur03Test.php tests/Feature/Procurement/StockPurchaseReceiptPur03Test.php` | green (the PUR-03 tests now pass `roleName:`) |
| T06 | `php vendor/bin/phpunit tests/Feature/Procurement/ProcurementAttachmentPur04Test.php` | green |
| T08 | `php vendor/bin/phpunit tests/Unit/Architecture/PurchasingLockOrderPur04Test.php` | green |
| full PUR-04 MySQL | `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter Pur04` | green |
| reconciliation | `SELECT price_source, COUNT(*) FROM purchase_order_lines GROUP BY price_source;` and `SELECT COUNT(*) FROM purchase_order_lines WHERE price_source = 'quotation' AND supplier_quotation_line_id IS NULL;` | every line has a source; 0 orphan quotation sources (a line whose price was edited loses its quotation link and source) |

## PUR-05
| Task | Command | Expected |
|---|---|---|
| T01 | `php artisan migrate --pretend` then (after DB backup) `php artisan migrate` | migrations `2026_12_29_000001/2`, additive |
| T01 | `php vendor/bin/phpunit tests/Feature/DataReset tests/Feature/Backup tests/Feature/Sandbox tests/Feature/Exports` | green |
| T02 | `php vendor/bin/phpunit tests/Feature/Procurement/GoodsReceiptPostingPur05Test.php tests/Feature/Procurement/StockPurchaseReceiptPur03Test.php tests/Feature/Procurement/SalesOrderProcurementReceiptTest.php` | green (RT-05-01, RT-05-04, RT-05-07) |
| T03/T05 | `php vendor/bin/phpunit tests/Feature/Procurement/GoodsReceiptQuarantineAndReversalPur05Test.php tests/Feature/Inventory tests/Feature/Returns` | green (RT-05-03, RT-05-05) |
| T04 | `php vendor/bin/phpunit tests/Feature/Procurement/PurchaseSubstitutionPur05Test.php` | green (RT-05-02) |
| T06 | `php vendor/bin/phpunit tests/Feature/Inventory tests/Feature/Exports` | green (journal filters, source column, condition ledger; RT-05-06) |
| T07 | `php vendor/bin/phpunit tests/Feature/Procurement/GoodsReceiptDocumentPur05Test.php` | green |
| T08 | `php vendor/bin/phpunit tests/Feature/Finance tests/Feature/SupplierInvoices` (whichever exists) | green |
| T09 | `php vendor/bin/phpunit tests/Unit/Architecture/PurchasingLockOrderPur05Test.php tests/Unit/Architecture` | green |
| full PUR-05 MySQL | `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter Pur05` | green |
| reconciliation | Σ accepted of posted GRN lines = Σ `supplier_receipt` movements linked to their receipts − Σ `supplier_receipt_reversal` of reversed GRNs; per GRN line `SUM(inventory_condition_movements.quantity)` ≥ 0 and = quarantine − released − written off − returned | equal; no negative quarantine |

PUR-04 / PUR-05 races (local `*_test` MySQL only, same rules as above):
`php tests/Concurrency/supplier_consultation_double_conversion_race.php --sessions=4 --rounds=2`,
`php tests/Concurrency/purchase_order_revision_vs_receipt_race.php --sessions=4 --rounds=2`,
`php tests/Concurrency/goods_receipt_double_posting_race.php --rounds=2`,
`php tests/Concurrency/goods_receipt_reversal_vs_consumption_race.php --rounds=2` — each exits 0, deadlock counter unchanged.

UI (PUR-04 + PUR-05): `$env:UPDATE_NAV_MANIFEST=1; npm run test:frontend; Remove-Item Env:UPDATE_NAV_MANIFEST` (new
Consultations / Archive sections; review the manifest diff and commit), then `npm run test:frontend`, `npx tsc --noEmit`,
`npm run build`.

## PUR-06 (Block B — costs, cost history, valuation)
| Task | Command | Expected |
|---|---|---|
| T01 | `php artisan migrate --pretend` then (after DB backup) `php artisan migrate` | `2026_12_30_000001/2`, additive (tables + permission provisioning) |
| T01 | `php vendor/bin/phpunit tests/Feature/DataReset tests/Feature/Backup tests/Feature/Sandbox` | green (registries cover the valuation tables) |
| T02–T04 | `php vendor/bin/phpunit tests/Unit/Inventory/ValuationMathPur06Test.php tests/Unit/Architecture/InventoryValuationSingleWriterPur06Test.php` | green |
| T02–T04 | `php vendor/bin/phpunit tests/Feature/Inventory/InventoryCostEnginePur06Test.php tests/Feature/Inventory/InventoryCostEngineCustomerReturnPur06Test.php` | green |
| T05 | `php vendor/bin/phpunit tests/Feature/Procurement/ExchangeRatePur06Test.php tests/Feature/Procurement/PurchaseOrderPricingTest.php tests/Feature/Finance/SupplierInvoiceApprovalTest.php` | green |
| T06–T08 | `php vendor/bin/phpunit tests/Feature/Inventory/InventoryValuationPagesPur06Test.php tests/Feature/Inventory/ValuationExportsPur06Test.php tests/Feature/Finance/ExportStudioTest.php` | green |
| regression | `php vendor/bin/phpunit tests/Feature/Inventory tests/Feature/Procurement tests/Feature/Returns tests/Unit/Architecture` | green |
| full PUR-06 MySQL | `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter Pur06` | green |
| races | `php tests/Concurrency/inventory_cost_state_concurrent_receipts_race.php --rounds=3 --database=commerce_erp_dev_test`, `php tests/Concurrency/invoice_approval_vs_receipt_race.php --rounds=5 --database=commerce_erp_dev_test` | exit 0, deadlocks +0 |
| reconciliation | per (org, variant): `inventory_cost_states.valued_quantity + unvalued_quantity` = on-hand of the variant; `total_value` = Σ `inventory_valuation_entries.value_delta`; no state with `total_value < 0` | 0 mismatches |

## PUR-07 (Block B — supplier returns, credit notes)
| Task | Command | Expected |
|---|---|---|
| T01 | `php artisan migrate --pretend` then (after DB backup) `php artisan migrate` | `2026_12_31_000001/2`, additive |
| T01 | `php vendor/bin/phpunit tests/Feature/DataReset tests/Feature/Backup tests/Feature/Sandbox tests/Feature/Finance/SupplierCreditPayablesPur07Test.php` | green (registry test included) |
| T02–T04 | `php vendor/bin/phpunit tests/Feature/Procurement/SupplierReturnPur07Test.php tests/Feature/Procurement/SupplierCreditNotePur07Test.php tests/Feature/Procurement/SupplierCreditAllocationPur07Test.php` | green; the "bug probe" tests target fixes in `e93ab3b` and must pass |
| T04 | `php vendor/bin/phpunit tests/Unit/Architecture/SupplierReturnLockOrderPur07Test.php tests/Unit/Architecture` | green |
| T06 | `php vendor/bin/phpunit tests/Feature/Procurement/SupplierReturnExportsPur07Test.php tests/Feature/Finance/ExportStudioTest.php` | green (if the Test Mode case expects 403 and gets 404, report it: assertion, not behavior) |
| payables | `php vendor/bin/phpunit tests/Feature/Finance` | green: remaining / overdue / forecast now net of credit, `paid` stays cash |
| regression | `php vendor/bin/phpunit tests/Feature/Procurement tests/Feature/Inventory tests/Feature/Contacts` | green (receipt reversal refused after a shipped return) |
| full PUR-07 MySQL | `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter Pur07` | green |
| races | `php tests/Concurrency/supplier_return_vs_reservation_race.php --rounds=4 --database=commerce_erp_dev_test`, `php tests/Concurrency/supplier_credit_allocation_vs_payment_race.php --rounds=4 --database=commerce_erp_dev_test` | exit 0, deadlocks +0 |
| reconciliation | per credit note: Σ active `supplier_credit_allocations.amount` ≤ `total_ttc`; per obligation: cash posted + active credit ≤ planned; per return line `credited_quantity` ≤ `quantity` | 0 rows over |

## PUR-08 (Block B — supplier advances, statements, aging, financial exports)
| Task | Command | Expected |
|---|---|---|
| T01 | `php artisan migrate --pretend` then (after DB backup) `php artisan migrate` | `2027_01_02_000001`, additive (`is_advance`, allocation `effective_date` / `allocated_by_user_id`) |
| T01/T02 | `php vendor/bin/phpunit tests/Feature/Finance/SupplierAdvancePur08Test.php tests/Unit/Architecture/SupplierAdvanceLockOrderPur08Test.php` | green except `..._bug_probe` tests: they must pass after `c2b0994` |
| T02 | `php vendor/bin/phpunit tests/Feature/Finance/SupplierStatementAgingPur08Test.php` | green (F-2 continuity, F-3 aging = calculator) |
| T03/P8-10 | `php vendor/bin/phpunit tests/Feature/Finance/PurchaseReportsPur08Test.php tests/Feature/Finance/ExportStudioTest.php tests/Feature/Finance/FinanceMonthlyAccountingPackageTest.php` | green (package iterates every part, supplier parts included) |
| T04/T05 | `php vendor/bin/phpunit tests/Feature/Finance/SupplierFicheHttpPur08Test.php tests/Feature/Finance/FinanceOutgoingPaymentHttpTest.php tests/Feature/Finance/FinanceMonthlySituationPageTest.php` | green |
| regression | `php vendor/bin/phpunit tests/Feature/Finance tests/Feature/Procurement tests/Unit/Architecture` | green (duplicate warning: older tests creating a manual supplier obligation that matches an approved invoice installment now need `confirm_duplicate`) |
| full PUR-08 MySQL | `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter Pur08` | green |
| race | `php tests/Concurrency/supplier_advance_double_allocation_race.php --rounds=4 --database=commerce_erp_dev_test` | exit 0, deadlocks +0 |
| reconciliation | per advance: Σ allocations ≤ amount; per obligation: posted cash + active credit ≤ planned; per supplier and currency: statement closing at today = Σ open obligations − unallocated advances − unallocated credits (aging `net`) | 0 mismatches |

## Frontend
```powershell
npx tsc --noEmit
npx vitest run
npm run build
```

## MySQL (critical + targeted)
```powershell
php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/Procurement tests/Feature/Inventory tests/Feature/Finance
```

## Concurrency (MySQL, local `*_test` only)
PUR-02 T14 scripts (run each against a local `*_test` database, e.g. `--database=commerce_erp_dev_test`):
`php tests/Concurrency/procurement_receipt_vs_po_cancel_race.php --sessions=4 --rounds=2`,
`php tests/Concurrency/procurement_receipt_vs_sales_cancel_race.php --sessions=4 --rounds=2`,
`php tests/Concurrency/inventory_transfer_vs_confirm_race.php --sessions=4 --rounds=2`,
`php tests/Concurrency/supplier_invoice_po_line_approval_race.php --sessions=4 --rounds=2`,
`php tests/Concurrency/finance_obligation_cancel_vs_instrument_race.php --sessions=4 --rounds=2` — each exits 0 with the
InnoDB deadlock counter unchanged. Also re-run `transfer_receipt_race.php` and `transfer_priority_race.php` (T14 changed
transfer lock order).

| Script | Command |
|---|---|

PUR-03 T10 scripts (same rules):
`php tests/Concurrency/purchase_order_double_approval_race.php --sessions=4 --rounds=2`,
`php tests/Concurrency/stock_receipt_vs_po_edit_race.php --sessions=4 --rounds=2`,
`php tests/Concurrency/replenishment_proposal_accept_race.php --sessions=4 --rounds=2` — each exits 0, deadlocks +0.
