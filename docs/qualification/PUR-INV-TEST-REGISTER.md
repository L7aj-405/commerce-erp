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
| frontend (T10/T17/T21) | `npx vitest run tests/Frontend/return-inspection.test.ts tests/Frontend/sourcing-remaining.test.ts` | green |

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
| Script | Command |
|---|---|
