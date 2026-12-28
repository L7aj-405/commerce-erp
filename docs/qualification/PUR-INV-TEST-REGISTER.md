# PUR & INV — Test command register (owner-executed)

Working directory: `C:\Users\toshiba\Project dev\Work Laravel\claude\commerce-erp`, branch
`feat/procurement-inventory-lifecycle`. PHP: `C:\laragon\bin\php\php-8.4.12-nts-Win32-vs17-x64\php.exe` (abbreviated `php`).
Prerequisites: `composer install`, `npm ci`; MySQL tests need the local `commerce_erp_dev_test` database (phpunit.mysql.xml).
Run in this order; stop at the first failure and send the output.

## Final validation run — Blocks A, B and C (owner-executed, PowerShell, in this order)
Stop at the first failure and send the output. Three databases are involved, never mixed:
- `commerce_erp` — **local development database** (manual UAT). Only batch 1 touches it: backup, then `migrate`.
- `commerce_erp_dev_test` — **automated MySQL tests** (`phpunit.mysql.xml`, `RefreshDatabase` wipes it each run).
- `commerce_erp_race_test` — **concurrency scripts** (migrated once in batch 9; the scripts refuse any non `*_test` / `*_dev` name).
SQLite batches use an in-memory database (`phpunit.xml`) and touch no MySQL database.

### Batch 0 — environment and database safety
```powershell
Set-Location "C:\Users\toshiba\Project dev\Work Laravel\claude\commerce-erp"
$php = "C:\laragon\bin\php\php-8.4.12-nts-Win32-vs17-x64\php.exe"
$mysqlBin = "C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin"
git status --short --branch
git log --oneline -1
& $php -v
& $php artisan about --only=environment
& $php artisan tinker --execute="echo DB::connection()->getDatabaseName();"
```
Expected: branch `feat/procurement-inventory-lifecycle`, clean tree except the five owner-local paths, PHP 8.4, environment
`local`, database `commerce_erp`. If the database is anything else, stop.

### Batch 1 — backup and migration validation (local development database `commerce_erp`)
```powershell
New-Item -ItemType Directory -Force "..\backups\pur-inv-final" | Out-Null
& "$mysqlBin\mysqldump.exe" -u root -p --single-transaction --routines --triggers commerce_erp --result-file="..\backups\pur-inv-final\commerce_erp-before-migrate.sql"
& $php artisan migrate:status
& $php artisan migrate --pretend
& $php artisan migrate
& $php artisan migrate:status
```
Expected: dump file non-empty; `--pretend` lists only the pending migrations of `PUR-INV-FINAL-HANDOVER.md` §E (create /
add statements only, no drop); afterwards all ran. Never `migrate:fresh` here. Restore if needed:
`Get-Content "..\backups\pur-inv-final\commerce_erp-before-migrate.sql" | & "$mysqlBin\mysql.exe" -u root -p commerce_erp`.

### Batch 2 — changed-file formatting and architecture guards (SQLite)
```powershell
git fetch origin staging
$changed = git diff --name-only --diff-filter=ACMR origin/staging -- "*.php"
$changed.Count
& $php vendor/bin/pint --test $changed
& $php vendor/bin/phpunit tests/Unit/Architecture
& $php vendor/bin/phpunit tests/Feature/Security tests/Feature/Tenancy
```
Expected: same scope as the CI job `pint-changed` (every PHP file changed against staging, 459 at `90ff7c7`),
`{"result":"passed"}`; architecture and security suites green. If `origin/staging` is not reachable, use the baseline commit:
`git diff --name-only --diff-filter=ACMR 90ff7c7 -- "*.php"`.

### Batch 2b — ARCH-FIX-01 retest (architecture guards, POS lock order, tenant isolation)
```powershell
& $php vendor/bin/phpunit tests/Unit/Architecture/AuditCoverageTest.php tests/Unit/Architecture/InventoryBalanceLockOrderTest.php tests/Unit/Architecture/TenantScopingTest.php
& $php vendor/bin/phpunit tests/Unit/Architecture
& $php vendor/bin/phpunit tests/Feature/Pos/PosCheckoutLockOrderArchFix01Test.php tests/Feature/Pos/PosStockConflictRecoveryTest.php tests/Feature/Pos/PosOrganizationStockSourcingTest.php
& $php vendor/bin/phpunit tests/Feature/Pos tests/Feature/Sales
& $php vendor/bin/phpunit tests/Feature/Inventory/InventoryCountTenantIsolationArchFix01Test.php tests/Feature/Procurement/PurchasingDocumentTenantIsolationArchFix01Test.php tests/Feature/Procurement/ProcurementSupplierChangePur02Test.php
& $php vendor/bin/phpunit tests/Feature/Inventory tests/Feature/Procurement tests/Feature/Finance/PurchaseReportsPur08Test.php
& $php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/Pos tests/Feature/Inventory/InventoryCountTenantIsolationArchFix01Test.php
& $php tests/Concurrency/pos_checkout_vs_order_confirmation_race.php --rounds=4 --credit-probe --database=commerce_erp_race_test
```
Expected: the three architecture tests green (0 unreviewed audit concerns, no direct balance lock outside the locker, 0
unreviewed tenant queries); POS and sales green with unchanged checkout behaviour; isolation tests green; race exits 0 with
no deadlock. Command change: `procurement:restore-requirement` now needs `--organization=<id>`. Review:
`ARCH-FIX-01-REVIEW.md`.

### Batch 2c — REGRESSION-FIX-01 retest (the 52 tests of the full SQLite run, then the run itself)
```powershell
& $php vendor/bin/phpunit --display-phpunit-notices --display-skipped tests/Feature/Settings/OrganizationDataResetInventoryLedgerRegressionFix01Test.php tests/Feature/Settings/OrganizationDataResetEngineTest.php tests/Feature/Settings/OrganizationDataResetApiTest.php tests/Feature/Settings/SelectiveDataResetTest.php tests/Feature/Finance/FiscalDataProtectionTest.php tests/Feature/Sandbox/SandboxHardeningTest.php tests/Feature/Attention/InvoiceAttentionTest.php tests/Feature/Attention/QuotationAttentionTest.php tests/Feature/Attention/SalesOrderAttentionTest.php tests/Feature/FollowUps/FollowUpRecurringTest.php tests/Feature/Integrations/WooCommerce/StockSyncTest.php tests/Feature/Inventory/ReservedBalanceResetRegressionTest.php tests/Feature/Procurement/SalesOrderProcurementReceiptTest.php
& $php vendor/bin/phpunit --display-phpunit-notices tests/Feature/Finance/SupplierCreditPayablesPur07Test.php tests/Feature/Procurement/SupplierReturnExportsPur07Test.php tests/Feature/Finance/SupplierDocumentsBlockCTest.php tests/Feature/Procurement/SupplierCreditAllocationPur07Test.php tests/Feature/Procurement/SupplierCreditNotePur07Test.php tests/Feature/Finance/SupplierInvoiceApprovalPur02Test.php tests/Feature/Finance/FinanceOutgoingPaymentPur02Test.php tests/Unit/MoroccoLegalTimeTest.php tests/Feature/Finance/SupplierInvoiceAttachmentTest.php
& $php vendor/bin/phpunit --display-phpunit-notices tests/Feature/Procurement/ReplenishmentPur03Test.php tests/Feature/Procurement/StockPurchaseReceiptPur03Test.php tests/Feature/Settings/PurchasingPoliciesPur03Test.php tests/Feature/Procurement/PurchaseOrderApprovalPur03Test.php tests/Feature/Procurement/PurchaseOrderCloseAndCancelPur02Test.php tests/Feature/Procurement/PurchasingStoreScopePur03Test.php tests/Feature/Procurement/GoodsReceiptPostingPur05Test.php tests/Feature/Inventory/InventoryStockQueryTest.php
& $php vendor/bin/phpunit --display-phpunit-notices tests/Feature/Inventory/CompletedTransfersVisibilityTest.php tests/Feature/Inventory/InventoryIntegrityPur02Test.php tests/Feature/Inventory/InventoryCostEnginePur06Test.php tests/Feature/Finance/ExportStudioTest.php tests/Feature/Finance/FinanceMonthlyAccountingPackageTest.php tests/Feature/Inventory/ValuationExportsPur06Test.php
& $php vendor/bin/phpunit tests/Unit/Architecture
& $php vendor/bin/phpunit --display-phpunit-notices --display-skipped
```
Expected: the first five commands green; the last (complete SQLite suite, ~33 min) 0 errors, 0 failures, 6 skipped
(`LockOrderPur02Test`, MySQL only), 0 PHPUnit notices. Then on MySQL:
`& $php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/Settings/OrganizationDataResetInventoryLedgerRegressionFix01Test.php tests/Feature/Settings/OrganizationDataResetEngineTest.php tests/Feature/Procurement/PurchaseOrderApprovalPur03Test.php tests/Feature/Inventory/InventoryCostEnginePur06Test.php tests/Feature/Procurement/LockOrderPur02Test.php`.
Review: `PUR-INV-REGRESSION-FIX-01.md`.

### Batch 2d — MySQL-REGRESSION-FIX (the 1 error + 3 failures of the full MySQL run)
Owner result before the fix: full SQLite 4,465 green (6 MySQL-only skips); MySQL critical 519/519; frontend 207/207;
full MySQL 1 error (R-13 `instrument_id`), 3 failures (consultations navigation, POS lock-order quoting, audit JSON text).
```powershell
$php = "C:\laragon\bin\php\php-8.4.12-nts-Win32-vs17-x64\php.exe"
$t = "tests/Feature/Procurement/DiagnoseProcurementFinanceCommandTest.php", "tests/Feature/Platform/NavigationDestinationAuthorizationTest.php", "tests/Feature/Pos/PosCheckoutLockOrderArchFix01Test.php", "tests/Feature/Procurement/PurchaseOrderPricingTest.php"
& $php vendor/bin/phpunit --display-phpunit-notices @t; & $php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --display-phpunit-notices @t; npm run test:frontend
```
Expected: green on both drivers; frontend 207/207 (`navigation-registry.test.ts` reads the updated manifest). Then the
full MySQL run once: 0 errors, 0 failures. Review: `PUR-INV-REGRESSION-FIX-01.md` § MySQL round.

### Batch 3 — targeted new-feature tests, Block C (SQLite)
```powershell
& $php vendor/bin/phpunit tests/Feature/Finance/SupplierDocumentsBlockCTest.php
& $php vendor/bin/phpunit tests/Feature/Inventory/InventoryCountLifecycleInv01Test.php tests/Feature/Inventory/InventoryCountApprovalInv01Test.php tests/Feature/Inventory/InventoryCountFreezeInv01Test.php tests/Feature/Inventory/InventoryCountPdfLimitInv01Test.php
& $php vendor/bin/phpunit tests/Feature/Inventory/InventoryHistoryInv02Test.php tests/Feature/Inventory/InventoryPeriodReconciliationInv02Test.php tests/Feature/Inventory/InventoryPeriodClosureInv02Test.php tests/Feature/Inventory/InventoryPeriodCustomerReturnInv02Test.php
& $php vendor/bin/phpunit tests/Feature/Inventory/InventoryHistoryCoverageInv02Test.php tests/Feature/Inventory/InventoryHistoryHttpInv02Test.php
& $php vendor/bin/phpunit tests/Feature/Inventory/InventoryHistoryExportsInv02Test.php tests/Feature/Finance/InventoryClosingDossierInv02Test.php
& $php vendor/bin/phpunit tests/Feature/Qualification/PurInvLifecycleEndToEndTest.php tests/Feature/Qualification/PurInvLifecycleNegativeTest.php
```
Expected: green, including every `*_bug_probe` test (each targets a fix already committed; a failing probe is a defect).
Watch point: `InventoryHistoryHttpInv02Test` expects Test Mode to redirect GET requests to `/test-mode` and refuse POSTs
with 403 `SANDBOX_DOMAIN_UNAVAILABLE` (behaviour of `ResolveSandboxContext`). The older
`InventoryValuationPagesPur06Test::test_pages_do_not_exist_in_test_mode` expects 404 for the same situation: if it fails
with a redirect, the assertion is wrong, not the isolation (the page stays unreachable). Report it; do not change code.

### Batch 4 — backend regression, Blocks A and B (SQLite)
```powershell
& $php vendor/bin/phpunit tests/Feature/Procurement tests/Feature/Quotations
& $php vendor/bin/phpunit tests/Feature/Inventory tests/Feature/Returns tests/Unit/Inventory
& $php vendor/bin/phpunit tests/Feature/Finance tests/Feature/Contacts
& $php vendor/bin/phpunit tests/Feature/Sales tests/Feature/Pos tests/Feature/Fulfillment tests/Feature/Mcp
& $php vendor/bin/phpunit tests/Feature/Sandbox tests/Feature/Settings tests/Feature/CommercialPolicies tests/Feature/Policies tests/Feature/Documents
```
Expected: green. Known: older tests creating a manual supplier obligation equal to an approved installment need
`confirm_duplicate` (PUR-08).

### Batch 5 — complete SQLite suite
```powershell
& $php -d memory_limit=2G vendor/bin/phpunit
```
Expected: green (catches suites outside batches 2–4).

### Batch 6 — frontend: navigation manifest, tests, TypeScript, production build
```powershell
$env:UPDATE_NAV_MANIFEST = "1"; npm run test:frontend; Remove-Item Env:UPDATE_NAV_MANIFEST
git diff --stat tests/Fixtures/navigation-manifest.json
npm run test:frontend
npx tsc --noEmit
npm run build
```
Expected: the manifest diff adds only `/inventory/counts` and the four `/inventory/history/*` pages (commit it); tests
green; 0 TypeScript errors; build succeeds.

### Batch 7 — MySQL critical suites (`commerce_erp_dev_test`)
```powershell
& "$mysqlBin\mysql.exe" -u root -p -e "CREATE DATABASE IF NOT EXISTS commerce_erp_dev_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
& $php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter "Pur0[2-8]|Inv0[12]|BlockC|PurInvLifecycle"
& $php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/Procurement tests/Feature/Inventory tests/Feature/Finance tests/Feature/Qualification
```
Expected: green.

### Batch 8 — MySQL complete suite (`commerce_erp_dev_test`, long)
```powershell
& $php -d memory_limit=4G vendor/bin/phpunit -c phpunit.mysql.xml
```
Expected: green. Run once, at the final gate.

### Batch 9 — MySQL concurrency (`commerce_erp_race_test`)
```powershell
& "$mysqlBin\mysql.exe" -u root -p -e "CREATE DATABASE IF NOT EXISTS commerce_erp_race_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
$env:DB_DATABASE = "commerce_erp_race_test"; & $php artisan tinker --execute="echo DB::connection()->getDatabaseName();"
& $php artisan migrate --force; Remove-Item Env:DB_DATABASE
& "$mysqlBin\mysql.exe" -u root -p -e "SHOW ENGINE INNODB STATUS\G" | Select-String "LATEST DETECTED DEADLOCK" 
$races = @(
  "procurement_receipt_vs_po_cancel_race.php --sessions=4 --rounds=2", "procurement_receipt_vs_sales_cancel_race.php --sessions=4 --rounds=2",
  "inventory_transfer_vs_confirm_race.php --sessions=4 --rounds=2", "supplier_invoice_po_line_approval_race.php --sessions=4 --rounds=2",
  "finance_obligation_cancel_vs_instrument_race.php --sessions=4 --rounds=2", "transfer_receipt_race.php --rivals=4 --rounds=2",
  "transfer_priority_race.php --rounds=3", "purchase_order_double_approval_race.php --sessions=4 --rounds=2",
  "stock_receipt_vs_po_edit_race.php --sessions=4 --rounds=2", "replenishment_proposal_accept_race.php --sessions=4 --rounds=2",
  "supplier_consultation_double_conversion_race.php --sessions=4 --rounds=2", "purchase_order_revision_vs_receipt_race.php --sessions=4 --rounds=2",
  "goods_receipt_double_posting_race.php --rounds=2", "goods_receipt_reversal_vs_consumption_race.php --rounds=2",
  "inventory_cost_state_concurrent_receipts_race.php --rounds=3", "invoice_approval_vs_receipt_race.php --rounds=5",
  "supplier_return_vs_reservation_race.php --rounds=4", "supplier_credit_allocation_vs_payment_race.php --rounds=4",
  "supplier_advance_double_allocation_race.php --rounds=4", "inventory_count_double_post_race.php --rounds=3",
  "inventory_count_post_vs_sale_race.php --rounds=4", "inventory_count_two_counters_race.php --rounds=5",
  "inventory_period_close_vs_backdated_write_race.php --rounds=4", "inventory_count_post_vs_period_close_race.php --rounds=4",
  "inventory_integrity_race.php --sessions=4 --rounds=2", "reserved_balance_reconciliation_race.php --rounds=3",
  "pos_checkout_vs_order_confirmation_race.php --rounds=4 --credit-probe"
)
foreach ($race in $races) {
  $parts = $race -split " "
  & $php "tests/Concurrency/$($parts[0])" $parts[1..($parts.Length - 1)] --database=commerce_erp_race_test
  if ($LASTEXITCODE -ne 0) { Write-Host "FAILED: $race"; break }
}
& "$mysqlBin\mysql.exe" -u root -p -e "SHOW ENGINE INNODB STATUS\G" | Select-String "LATEST DETECTED DEADLOCK"
```
Expected: every script exits 0 (the loop stops and names the first failure); no new "LATEST DETECTED DEADLOCK" section
after the run compared with before (or the same timestamp). The tinker line must print `commerce_erp_race_test` before
`migrate` runs; if it prints `commerce_erp`, stop.

### Batch 9b — CONCURRENCY-FIX-01 retest (`commerce_erp_race_test`)
Owner result before the fix: 27 scripts, 23 passed; failed: `inventory_transfer_vs_confirm_race`,
`supplier_invoice_po_line_approval_race` (B#2), `inventory_cost_state_concurrent_receipts_race`, POS
`credit_limit_bug_probe #1`; 12 server-wide deadlocks. Same preparation as batch 9 (database migrated, tinker prints
`commerce_erp_race_test`). Targeted PHPUnit first (SQLite, then MySQL):
```powershell
$php = "C:\laragon\bin\php\php-8.4.12-nts-Win32-vs17-x64\php.exe"
$t = "tests/Feature/Procurement/LockOrderPur02Test.php", "tests/Feature/Procurement/GoodsReceiptPostingPur05Test.php", "tests/Feature/Pos/PosCheckoutLockOrderArchFix01Test.php", "tests/Feature/Inventory", "tests/Feature/Procurement", "tests/Feature/Pos", "tests/Feature/Sales", "tests/Feature/Finance/SupplierInvoiceApprovalPur02Test.php", "tests/Unit/Architecture"
& $php vendor/bin/phpunit --display-phpunit-notices @t
& $php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --display-phpunit-notices @t
```
Then the four affected races, then all 27 (batch 9 loop, unchanged list):
```powershell
$deadlocks = { & "$mysqlBin\mysql.exe" -u root -p -N -e "SELECT COUNT FROM information_schema.INNODB_METRICS WHERE NAME='lock_deadlocks'" }
& $deadlocks
foreach ($race in "inventory_transfer_vs_confirm_race.php --sessions=4 --rounds=2", "supplier_invoice_po_line_approval_race.php --sessions=4 --rounds=2", "inventory_cost_state_concurrent_receipts_race.php --rounds=3", "pos_checkout_vs_order_confirmation_race.php --rounds=4 --credit-probe") {
  $parts = $race -split " "; & $php "tests/Concurrency/$($parts[0])" $parts[1..($parts.Length - 1)] --database=commerce_erp_race_test
  if ($LASTEXITCODE -ne 0) { Write-Host "FAILED: $race"; break }
}
& $deadlocks
```
Expected: the four exit 0; POS prints both `credit_limit_bug_probe` lines PASS (each now waits until both transactions
are seen queued on the customer row; a timeout line means the overlap was not reached, not a pass); the deadlock counter
is the same before and after. Then batch 9 in full: 27 × exit 0, counter unchanged. The lock-order tests in
`LockOrderPur02Test` run only on MySQL (skipped on SQLite: 6 → 10 skips is expected there, also in the full SQLite run). Review:
`PUR-INV-CONCURRENCY-FIX-01.md`.

### Batch 10 — financial and inventory reconciliation (local development database, read only)
Run the SQL of `PUR-INV-RECONCILIATION-PROCEDURES.md` R-A → R-F against `commerce_erp`
(`& "$mysqlBin\mysql.exe" -u root -p commerce_erp`), then after the UAT session again. Expected: 0 mismatch rows; legacy
rows listed by R-A.2 classified (QA data), not corrected by hand. Also run the A-04 read-only diagnostic (R-A.4: balances
with `reserved > on_hand`): 0 rows is the precondition for the deferred reservation constraint.

### Batch 11 — dependency security audits
```powershell
composer audit --no-dev
composer audit
npm audit --omit=dev
npm audit
```
Expected: no advisory of severity high or critical on production dependencies; report any other finding (no automatic fix:
`npm audit fix` / version bumps only after review).

### Batch 12 — browser UAT
`PUR-INV-FINAL-HANDOVER.md` §C on `composer run dev` (http://localhost:8000) with the `commerce_erp` users.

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
| T01 | `php vendor/bin/phpunit tests/Feature/Settings tests/Feature/Sandbox` | green (registries cover the new tables) |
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
| T01 | `php vendor/bin/phpunit tests/Feature/Settings tests/Feature/Sandbox tests/Feature/Exports` | green |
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
| T01 | `php vendor/bin/phpunit tests/Feature/Settings tests/Feature/Sandbox` | green (registries cover the valuation tables) |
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
| T01 | `php vendor/bin/phpunit tests/Feature/Settings tests/Feature/Sandbox tests/Feature/Finance/SupplierCreditPayablesPur07Test.php` | green (registry test included) |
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

## Block C — Block B decision closure (credit notes, supplier documents)
| Task | Command | Expected |
|---|---|---|
| gating + documents | `php vendor/bin/phpunit tests/Feature/Finance/SupplierDocumentsBlockCTest.php` | green: credit-note creation / approval refused when supplier invoices are disabled; PDF, void and allocation still work; send = one mail + one communication |
| regression | `php vendor/bin/phpunit tests/Feature/Procurement/SupplierCreditNotePur07Test.php tests/Feature/Procurement/SupplierCreditAllocationPur07Test.php tests/Feature/Finance/SupplierFicheHttpPur08Test.php` | green |

## INV-01 (Block C — physical inventory)
| Task | Command | Expected |
|---|---|---|
| T01 | `php artisan migrate --pretend` then (after DB backup) `php artisan migrate` | `2027_01_03_000001/2`, additive (`inventory_balances.count_freeze_session_id`, organisation thresholds, 5 tables, permissions) |
| T01/T02 | `php vendor/bin/phpunit tests/Feature/Inventory/InventoryCountLifecycleInv01Test.php tests/Feature/Inventory/InventoryCountApprovalInv01Test.php tests/Feature/Inventory/InventoryCountFreezeInv01Test.php` | green; `test_resubmitting_after_a_partial_recount_keeps_already_approved_lines_bug_probe` passes after `c3b7089` |
| T02 | `php vendor/bin/phpunit tests/Unit/Architecture/InventoryCountLockOrderInv01Test.php tests/Unit/Architecture` | green |
| shared write path | `php vendor/bin/phpunit tests/Feature/Inventory tests/Feature/Mcp` | green (`AdjustInventoryAction::record()` refactor, freeze check in the balance locker) |
| T03 | `php vendor/bin/phpunit tests/Feature/Settings tests/Feature/CommercialPolicies tests/Feature/Documents` | green (thresholds in policies, new document templates registered) |
| frontend | batch 8 (navigation registry now lists `/inventory/counts`) | green after manifest regeneration |
| MySQL | `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter Inv01` | green |
| races | `php tests/Concurrency/inventory_count_double_post_race.php --rounds=3 --database=commerce_erp_dev_test`, `php tests/Concurrency/inventory_count_post_vs_sale_race.php --rounds=4 --database=commerce_erp_dev_test`, `php tests/Concurrency/inventory_count_two_counters_race.php --rounds=5 --database=commerce_erp_dev_test` | exit 0, posted once, counted = sum of both counters, deadlocks +0 |
| reconciliation | R-D in `PUR-INV-RECONCILIATION-PROCEDURES.md` | 0 rows |

## INV-02 (Block C — history, reconciliation, closure)
| Task | Command | Expected |
|---|---|---|
| T01 | `php artisan migrate --pretend` then `php artisan migrate` | `2027_01_04_000001/2`, additive; one `inventory_period_locks` row per organisation |
| T01 | `php vendor/bin/phpunit tests/Feature/Inventory/InventoryHistoryInv02Test.php tests/Feature/Inventory/InventoryPeriodReconciliationInv02Test.php tests/Feature/Inventory/InventoryPeriodClosureInv02Test.php` | green |
| guard regression | `php vendor/bin/phpunit tests/Feature/Inventory tests/Feature/Procurement tests/Feature/Returns tests/Feature/Pos` | green: every movement / valuation insert now reads the period row (no closing → unchanged behaviour) |
| T02 | `php vendor/bin/phpunit tests/Feature/Finance/ExportStudioTest.php tests/Feature/Finance/FinanceMonthlyAccountingPackageTest.php` | green (5 inventory reports, `inventory_closing` dossier part) |
| MySQL | `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter Inv02` | green |
| race | `php tests/Concurrency/inventory_period_close_vs_backdated_write_race.php --rounds=4 --database=commerce_erp_dev_test` | exit 0: a write dated ≤ D is either in the snapshot or refused; deadlocks +0 |
| reconciliation | R-E in `PUR-INV-RECONCILIATION-PROCEDURES.md` | identity gaps 0, continuity true, snapshot = as-of |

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
