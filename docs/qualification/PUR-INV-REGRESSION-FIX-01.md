# PUR-INV — Regression remediation round 01

Input: owner's complete SQLite run (4459 tests, 40374 assertions, 35 errors, 17 failures, 6 skipped, 1 PHPUnit
notice, 32:59). Branch `feat/procurement-inventory-lifecycle`, local only. Nothing below was executed by the agents:
only `php -l` and Pint on changed files, plus static scans. No result here is a PASS until the owner's retest.

Models: Opus (lead) for the reset engine, purchase-order approval, valuation, audit sweep, payment date, closed
remainder, final review. Sonnet for three fixture groups and the reset regression test, each on its own files, every
diff reviewed by the lead before commit.

## 1. The 52 unsuccessful tests and their root causes

| # | Root cause | Tests | Classification |
|---|---|---|---|
| R1 | `inventory_count_sequences` listed in the Sales & Catalog reset bundles; the sequence guard (correctly) refuses any plan that touches a sequence | 19 errors + 2 failures (`FiscalDataProtectionTest::test_full_reset_preview_api…`, `OrganizationDataResetApiTest::test_supplier_reset…`): InvoiceAttention, QuotationAttention, SalesOrderAttention, FiscalDataProtection (2), FollowUpRecurring, WooCommerce StockSync, ReservedBalanceResetRegression (2), SalesOrderProcurementReceipt, SandboxHardening, OrganizationDataResetEngine (5), SelectiveDataReset (2), OrganizationDataResetApi | application defect |
| R2 | Supplier-invoices feature not enabled in two PUR-07 fixtures; Block C forbids new credit notes when it is off | SupplierCreditPayablesPur07Test (4), SupplierReturnExportsPur07Test (4) | outdated fixture |
| R3 | `SaveReplenishmentRuleAction` passed `null` as `oldValues` to `AuditLogger::record(array …)` on creation | ReplenishmentPur03Test (5) | application defect |
| R4 | Raw `DB::table()->value()` reads of decimal columns: SQLite returns `2` / `1500.5`, MySQL `2.0000` / `1500.5000` | StockPurchaseReceiptPur03Test (4), PurchasingPoliciesPur03Test (1) | incorrect assertion (SQLite environment) |
| R5 | 409 "Select an active organization": new members never activated; `roleName` passed positionally as membership `status` | InventoryStockQueryTest (2), PurchasingStoreScopePur03Test (2) | outdated fixture |
| R6 | Synthetic "missing movement" deletes now hit the restrict FK of PUR-06 valuation entries | CompletedTransfersVisibilityTest (1), InventoryIntegrityPur02Test (1) | outdated fixture |
| R7 | Condition-ledger export: fixture had no condition rows (422); permission matrix lacked the new report (200 vs 403) | ExportStudioTest (2) | outdated fixture / matrix |
| R8 | 12 parts / 18 downloads in one test exceed `throttle:10,1` | FinanceMonthlyAccountingPackageTest (1), ValuationExportsPur06Test (1) | outdated fixture |
| R9.1 | Test assumed Casablanca = UTC+1 on 2026-11-15; Morocco is on UTC+0 since 2026-09-20 (tz database 2026c+, see `MoroccoLegalTimeTest`; owner runtime 2026.6) | FinanceOutgoingPaymentPur02Test (1) | incorrect assertion (environment-dependent fixture); application correct |
| R9.2 | Supplier without payment term, draft without installments: approval correctly asks for a due date | SupplierInvoiceApprovalPur02Test (1) | outdated fixture |
| R9.3 | Credit-note `exchange_rate` (cast `decimal:8`) compared with `Decimal::compare`, limited to 4 decimals: every foreign-currency credit note failed approval | SupplierCreditAllocationPur07Test (1) | application defect |
| R9.4 | `CreatePurchaseOrderFromProcurementRequirementsAction` decided approval on the caller's in-memory Organization; a threshold stored after it was loaded was ignored and the order was placed | PurchaseOrderApprovalPur03Test (1) | application defect (financial authorization) |
| R9.5 | Since PUR-03 T03 only an order placed with the supplier is receivable; a closed last remainder makes the order Received, so the refusal comes from the line guard (`purchase_order_line_id`), before the quantity check | PurchaseOrderCloseAndCancelPur02Test (1) | incorrect assertion (contract moved) |

Total: 35 errors + 17 failures = 52. Unresolved: none (pending owner retest).

## 2. Fixes

**R1 — reset engine** (`939f293`)
- `inventory_count_sequences` added to the guard's sequence list (snapshot before/after, like every numbering
  table) and removed from every bundle and from the dependency order. The guard itself is unchanged.
- Sales & documents no longer deletes: count sessions/lines/entries/approvals, period closures/snapshots/locks,
  valuation entries, cost states, opening valuations (+ lines). These are inventory records; the scope already keeps
  on-hand balances, so keeping the matching valuation keeps value and quantity consistent.
- Valuation entries only lose links to rows this scope deletes: `purchase_order_line_id` (same rule as Suppliers &
  purchasing) and, through a new targeted operation `sales_and_documents.unlink_valuation_movements`, the movement of
  entries whose movement is removed. Other entries keep their movement; reversal links are no longer touched.
- New blocker `sales.closed_inventory_period`: a sales reset that would remove a movement dated on or before
  `inventory_period_locks.closed_through` is refused (required scope Catalog & stock, or reopen the period).
- The retained-reference safety net excludes exactly the rows the targeted unlink clears; the dependency order keeps
  the valuation→movement edge for it (only full SET NULL clears an edge).
- Selective reset: valuation, count and period tables are verified as protected counts.
- Catalog & stock and Full keep deleting the whole inventory ledger together (Block C decision, unchanged).

**R3** `oldValues: $old ?? []`; `$old === null` still selects `replenishment_rule.created` (`0bb55fe`).
**R9.3** `ValuationMath::cmp` (bcmath, same as supplier-invoice approval); a missing or non-positive rate is still
refused (`05ce7dc`).
**R9.4** `PurchaseOrderApproval::required()` reads the organisation row itself for every path (`5287c57`). Verified:
`forSalesOrder` delegates to `execute`; every placement passes `required()` or an authorized approval
(`TransitionsPurchaseOrders::place`); requirements become ORDERED only on placement; self-approval rule untouched;
below-threshold behaviour unchanged (existing test). The read is a plain read inside the PO transaction, as in
`SubmitPurchaseOrderAction`.
**Fixtures** (`ad333a4`): R2, R4–R8, R9.1, R9.2, R9.5 as in the table; all assertions kept exact (`assertSame`);
FKs never disabled; production rate limits unchanged (tests move past the window with `travel(61)->seconds()`); R9.5
additionally asserts no receipt, movement or received quantity change. R7: the condition ledger shows quantities only
and its page (`ConditionLedgerController`, `viewAny` on movements) and navigation use `inventory.view`; no stricter
decision exists, so the matrix entry was added with that justification.
**Owner's working-tree change** (`669b640`): Test Mode receipt POST 403 / show GET redirect, preserved, Pint-formatted.

## 3. Security and financial integrity review

- Sequence guard, fiscal-document protection, sandbox guard and tenant checks unchanged; the new operation is
  organisation-scoped and passes `assertOperationsSafe`.
- No valuation entry, cost state, count or period row is deleted by a sales reset any more; closed periods are frozen.
- Approval threshold now authoritative: closes a path where an order above the threshold could be placed unapproved.
- Credit-note approval: exchange-rate check exact with bcmath; supplier/currency refusals unchanged.
- No permission, rate limit, FK or assertion weakened; no historical record rewritten.

## 4. Recurrence review (group 10)

| Pattern | Result |
|---|---|
| Nullable audit payloads | AST sweep of the 85 changed files calling AuditLogger: only R3; all other `oldValues`/`newValues` variables are arrays |
| Positional audit arguments | AST sweep: 4th/5th positional = store/auditable everywhere; `UpdateOrganizationPoliciesAction` uses `PolicyAudit` (different signature) |
| Closure `use` lists | AST scan of 315 changed app files and all changed tests: no unbound variable (one by-reference `preg_match` output); mutation control detected |
| Raw `whereKey` | One left: `InventoryCostEngine::unmatchInvoice` kept `DB::table()->whereKey()` before its corrected twin. On a raw builder it is a dynamic where on a column `key`: silent no-op on SQLite, "Unknown column" on MySQL. Removed (`0bb55fe`). |
| Feature flags in fixtures | R2 only; LockOrderPur02Test and Pur07TestCase already enable it |
| Role/membership arguments | R5 only; other positional calls pass `'active'` as status |
| Stale organisation models | R9.4 fixed centrally; `SubmitPurchaseOrderAction` already reloads |
| Decimal normalization | R4 only (raw reads in tests); app formatters normalize |
| Reset/backup/sequence registries | All 35 tables created on the branch are in the backup schema and the reset engine; every `*_sequences` table except `sandbox_document_sequences` (Test Mode) is in the guard |
| Test Mode guards, GET redirect vs 403/404 | Owner fixes `6bff833`, `669b640`; no new occurrence found statically |
| Lock order / tenant scoping | Covered by the ARCH-FIX-01 scanners (batch 2b); no lock or tenant query added here |

Legacy POS checkout (`completeLegacyCheckout`): unchanged. The order is created inside the transaction before
confirmation takes the customer credit lock, so the stale-snapshot window documented in ARCH-FIX-01 §7 remains open;
it needs a POS owner decision.

Skipped (6): `LockOrderPur02Test` — its 6 tests skip in `setUp` off MySQL (row-lock clauses); they run in the MySQL
batches. `MoroccoLegalTimeTest` would skip only on a tz database older than 2026c (not the case here).
PHPUnit notice (1): most likely `SupplierInvoiceAttachmentTest::test_a_failed_write…`, a `createMock()` without
expectation (PHPUnit 12 notice); converted to `createStub()`. The report did not print the notice text: confirm with
`--display-phpunit-notices` in the retest.

## 5. New regression tests

`tests/Feature/Settings/OrganizationDataResetInventoryLedgerRegressionFix01Test.php`: sales reset keeps the inventory
ledger and unlinks only removed movements; closed-period blocker; count numbering protected in every scope; selective
protected tables. R9.4 is covered by the existing threshold test, which passes a stale organisation model; R9.5 gained
no-side-effect assertions.

## 6. Remaining risks and limitations

- Fixes stopped at the first failing line; later assertions in those tests have not run yet.
- Sales reset now leaves valuation entries of removed movements without a movement link (documented, consistent with
  kept balances); integrity reports that join valuation to movements will show them as unlinked.
- Selective reset blocks (does not unlink) a valuation entry whose movement it would remove; it never removes
  movements today.
- Legacy POS credit window (above). Closed-period check uses the business date stored on the movement
  (`COALESCE(occurred_at, DATE(created_at))`), as the history queries do.

## 7. Retest (owner, SQLite) — see register batch 2c

## 8. Commits

`939f293` reset · `5287c57` approval threshold · `05ce7dc` credit-note rate · `0bb55fe` audit payload + whereKey ·
`669b640` owner test · `ad333a4` fixtures · docs commit.

## R02 — "Affected count drifted while executing [sales_and_documents.inventory_movements]"

Owner retest: 374 tests, 1 error (`OrganizationDataResetEngineTest::test_sales_and_documents_reset_removes_the_complete_commercial_graph_only`).
Root cause (found by reading the code, not by running it): `supplier_return_lines` has a restrict FK to
`inventory_movements` and sorts late, so the Sales movement delete waits for it; meanwhile the topological sort runs the
next eligible operations: the reservation graph and `customer_returns`. The movement selection recognises sales
movements through exactly those rows, so at execution it matched fewer movements than the preview counted. This dates
from PUR-07; it was hidden by the sequence-guard error until 939f293.
Fix (`132ee52`): `OrganizationDataResetDependencyGraph::tablesSelectedThrough()` declares the tables each selection reads;
the order makes every such operation run before any operation deleting those tables. Affected-count, fingerprint and
rollback protection unchanged. Other scopes: Catalog, Full, Finance, Customers, Suppliers use whole-tenant or FK-ordered
selections; Users & access selections do not read deleted tables; selective reset works on id sets fixed at plan time.
Regression: `test_the_sales_movement_selection_runs_before_the_rows_it_selects_through`,
`test_no_reset_scope_deletes_a_table_before_an_operation_that_selects_through_it`.

## MySQL round — full MySQL run: 1 error, 3 failures

| ID | Root cause | Class | Fix | Commit |
|---|---|---|---|---|
| FIX-01 | `pur:diagnose` R-13 selected `finance_outgoing_payments.instrument_id`, which does not exist: the instrument points at the payment (`finance_payment_instruments.outgoing_payment_id`, unique per organisation). SQLite reads an unknown double-quoted identifier as a string literal, so only MySQL raised it. | Code defect (diagnostic, read-only) | Tenant-scoped `EXISTS` → `has_instrument`; one row per payment; no migration. Regression: direct and cleared-cheque payments in two organisations, counts unchanged. | `d1df826` |
| FIX-02 | Menu showed Consultations only with `procurement.consultations.manage` or `procurement.orders.create`; the controller serves the read-only pages with `procurement.view` (PUR-04: writes go through actions that check manage and the store). | Navigation / server mismatch | Menu, surfaced-access table and manifest say `procurement.view`; server rules unchanged, no new write permission. | `28b4c20` |
| FIX-03 | Listener matched `from "table"`; MySQL quotes with backticks. | Test defect (driver quoting) | Active grammar's `wrapTable()`; on MySQL also asserts both reads end with `for update`. App lock order unchanged (credit row locked in `CustomerCreditGuard::lockCustomer`, then balances through `InventoryBalanceLocker`). | `54a0b12` |
| FIX-04 | Assertion matched compact JSON text; MySQL's JSON column re-serializes. | Test defect (JSON format) | Decode and assert `lines[0]` price source, price and requirement; audit serialization unchanged. | `32871c0` |

Owner's frontend fixture changes from the run committed as `4af0e36`.
Recurrence sweep (branch changes since `90ff7c7`), static only:
- SQL quoting in tests: one other listener (`CompletedTransfersVisibilityTest`) already normalizes backticks.
- Raw JSON text assertions: none. The `like '%purchase_approval_threshold%'` match on key names does not depend on formatting.
- Invalid columns: every raw `DB::table` select, where, pluck and sum column in branch app code, aliased and joined tables included, was checked against the migrations. No other missing column; all flags were aliases or columns added in migration loops.
- Navigation versus controller: `NavigationDestinationAuthorizationTest` covers every destination; only Consultations failed.
- Decimal assertions: branch tests compare cast model attributes or normalized values. Raw decimal reads appear only in MySQL-only race scripts.

Limitation: the column check is a regex scan, not a parser; queries built dynamically or through Eloquent are not covered by it (the MySQL run is).
