# MA-00 — ERP stabilisation & business qualification

Branch `feat/ma-00-erp-stabilisation`, from `origin/staging` 554a2e5 (EX-01 merged). Date: 2026-12-13.
Scope: MA-00A…F as one batch. No redesign, no new module, no production access. QA ran on an isolated local MySQL 8.4
database (`ma00_qa`), seeded only through the existing QA seeders (`LocalVerificationSeeder`, `FinanceQaScenariosSeeder`).

## 1. Confirmed defects and corrections

| ID | Area | Severity | Status |
|---|---|---|---|
| D-01 | Inventory — shipped transfer stock still sellable at the source | **Critical (stock integrity)** | Fixed |
| D-02 | Export Studio fails to open on staging (CA encaissé) | High (deployment) | Root cause reproduced; deploy step + detection added |
| D-03 | `finance:reconcile` R-3 / R-5 report customer advances as variances | Medium (false financial alarm) | Fixed |

### D-01 — Units already shipped on a transfer request can be sold or written off at the source
- **Reproduction.** Depot 2 units, showroom minimum 2 → replenishment request for 2 → prepare → ship. Then (a) a sale of
  2 units fulfilled from the depot, or (b) a manual "decrease 2 (damaged)" at the depot. Both were accepted.
- **Expected.** Units on the truck can no longer be sold or removed at the source; reception always succeeds.
- **Actual.** Both operations succeeded; the reception then failed (`insufficient_source_stock`): the goods are physically
  at the showroom but the ledger can never record them. Stock silently diverges from reality.
- **Root cause.** `ShipTransferRequestAction` was "logistics only": the ledger moves on reception, and free lines
  (minimum replenishment / manual) were only *promises* honoured by other transfers, not by sales or adjustments
  (`ConfirmSalesOrderAction`, `ManualStockAdjustmentAction` check `on_hand − reserved`). Order-fulfilment lines were safe
  (already reserved for their order).
- **Correction.** `App\Services\Inventory\TransferTransitHold`: shipping reserves the free units at the source with an
  ordinary inventory reservation referencing the request; reception releases it and moves the stock in the same locked
  transaction. `ShowroomReplenishmentPlanner::committedOutgoing` no longer counts a held line twice (legacy shipped
  requests without a hold are still counted). Shipping now refuses, in French, units that were sold since preparation.
  No migration; requests already shipped before deployment carry no hold and are received as before.
- **Regression evidence.** `tests/Feature/Qualification/MA00TransferTransitHoldTest.php` (3 tests; the first two failed
  before the fix with "Shipped units were sold / written off at the source"). Browser: TRQ-000001 shipped in the UI →
  depot `reserved` 0→3 and 10→12 (two active holds); received → holds released, Sennheiser 8 → 5 depot + 3 showroom,
  `finance:reconcile` R-7 PASS, `inventory:reconcile-reserved-balances` 13 balances, 0 discrepancy.

### D-02 — Export Studio « L'export a échoué » when opened from CA encaissé (staging)
- **Investigation (deployment first).** Migrations are not run on deploy (`docker-entrypoint.sh`: `RUN_MIGRATIONS`
  defaults to `false`). EX-01 added `2026_12_12_000001_create_export_templates_tables`; opening the studio calls
  `GET /exports/{report}/options`, which reads `export_preferences` / `export_templates`.
- **Reproduction.** On `ma00_qa`, with that migration rolled back: options → HTTP 500
  `SQLSTATE[42S02] … export_preferences doesn't exist`, the studio shows « L'export a échoué. Réessayez. » — the reported
  symptom. With the migration applied: options 200 and every report works (section 4).
- **Root cause.** Release deployed without running its migration. (Staging itself could not be inspected from here: the
  operator must confirm with `php artisan migrate:status`.)
- **Correction.** No application change needed for the studio. Added detection: the System Health « Base de données »
  check now turns **critical** with the count and names of unapplied migrations (`SystemHealthService::pendingMigrations`,
  global metric, privileged owners only). Test: `SystemHealthTest::test_database_health_reports_migrations_that_were_not_applied`.

### D-03 — Reconciliation reports customer advances as anomalies
- **Reproduction.** QA data with two customer advances (PAY-000003 700 MAD, PAY-000004 900 MAD, unallocated).
  `finance:reconcile 1` → R-3 FAIL (expected 4 000, reported 5 600, variance 1 600) and R-5 FAIL
  (`payment_not_equal_to_allocations` ×2).
- **Expected.** An advance (posted payment with `customer_id`, not fully allocated — `ManageCustomerAdvanceAction`) is
  cash received: the monthly report correctly counts it. The check must not raise a material variance.
- **Root cause.** R-3 / R-5 predate customer advances: they required every payment to equal its allocations.
- **Correction.** R-3 expects Σ allocations + unallocated customer advances − refunds; R-5 still fails any payment
  allocated beyond its amount, and any unallocated amount on a payment without a customer (money with no destination).
  Order payments (no `customer_id`) keep the strict check, so the existing tampering test still fails as it should.
- **Regression evidence.** `FinanceReconcileCommandTest::test_a_customer_advance_is_reconciled_but_an_over_allocated_payment_is_not`;
  QA run now « No variance found » (R-1…R-10).

## 2. Remaining gaps (not fixed here — missing capabilities or follow-ups)

| Priority | Gap | Proposed slot |
|---|---|---|
| P1 | Transfer reception is all-or-nothing: no partial receipt, damaged units or quantity discrepancy at reception (only the preparation can reduce free lines). | MA-01 (inventory logistics) |
| P1 | Staging deployment must run migrations explicitly; consider a post-deploy `migrate --force` step in Coolify (operator decision). | Ops |
| P1 | QA data has no supplier invoices, expenses or financial-account opening positions: R-2 SKIPPED and R-8…R-10 PASS on 0 records. Supplier/expense reconciliation is covered only by the automated suites. | MA-0x QA seed extension |
| P2 | Stock page labels a transit hold as « Réservé (commandes) »; it is a transfer hold. Quantities are right, the label is not. | MA-01 |
| P2 | « CA encaissé » export (allocations, 4 000 MAD) and the CA encaissé page headline « Encaissements bruts » (all receipts incl. advances, 5 600 MAD) use close names for different figures; both are correct and labelled, but users may compare them. | MA-0x finance UX |
| P2 | Account-movements export defaults to the first account alphabetically when none is chosen (the page always passes one). | — |

No P0 remains open.

## 3. Areas validated without new defect
- **MA-00B** stock opening, adjustments, reservations, transfers, replenishment, last-unit concurrency and replay:
  `tests/Feature/Inventory` (233 tests) + qualification tests pass; R-7 (balance = Σ movements) PASS on QA data.
- **MA-00C** quotation → order → delivery → invoice → payment, partial deliveries/payments, returns, exchanges, credit
  notes, refunds, numbering, snapshots: `Sales`, `Returns`, `Exchanges`, `Pos`, `Fulfillment`, `Procurement` suites
  (830 tests) pass with the D-01 change; R-4 and R-6 PASS. Issued documents were not modified.
- **MA-00D** closed periods: every dated money mutation goes through `FinanceClosedPeriodGuard` directly or via a guarded
  action (instrument clearing → settlement, rejection → `ReversePaymentAction`). Dashboard receivables are shown per
  currency (2 500 EUR / 50 318 MAD), never summed. R-1, R-3, R-4, R-5 PASS.
- **MA-00E** export authorization (`finance.view` + `finance.export`, per request), store resolution identical to the
  finance screens, inventory exports carry no cost/value columns; health metrics restricted to privileged owners.
  Backups: export templates are still outside organization backups (known, EX-01 decision).

## 4. Browser evidence (local, `ma00_qa`, owner account, Chrome)
- CA encaissé → Exporter: studio opens, PDF preview of « CA encaissé » (2 records, total 4 000 MAD).
- All 11 registered reports from the browser session: options 200; PDF and XLSX previews in the three built-in modes and
  an XLSX download: 200 for `collections`, `collection_movements`, `receivables_aging`, `inventory_stock`,
  `inventory_movements`; a clean 422 « Aucune ligne ne correspond aux filtres » for reports with no QA data in the period
  (`invoices`, `unbilled_orders` default « finalized » category, `supplier_*`, `disbursements`, `account_movements` on
  the default EUR account).
- Migration rolled back → « L'export a échoué » + health « critical, 1 migration non appliquée »; re-applied → 200.
- Transfer TRQ-000001 prepared, shipped and received in the UI (D-01 evidence above).
- Arabic RTL + dark mode: dashboard and CA encaissé Export Studio render and preview correctly.
- **Not verified:** phone-width layout (the browser window could not be resized in this session; EX-01 had verified the
  studio with phone emulation), staging itself.

## 5. Migration and deployment
- No new migration in MA-00.
- **Staging prerequisite (D-02):** back up, then `php artisan migrate:status` — `2026_12_12_000001_create_export_templates_tables`
  must be `Ran`; otherwise `php artisan migrate --force`. Afterwards System Health « Base de données » must show 0 pending.
- After deployment: `php artisan finance:reconcile <org>` and `php artisan inventory:reconcile-reserved-balances --organization=<org>`
  (read-only previews) — both expected clean.
- CI: branch added to the complete-MySQL allowlist (`.github/workflows/hotfix-validation.yml`).
