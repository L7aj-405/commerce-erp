# PUR-02 — Existing workflow stabilisation and financial integrity: implementation specification (scope freeze, rev. 2)

Status: frozen scope, **approved 2026-12-25**; implementation on `feat/procurement-inventory-lifecycle` from staging `90ff7c7`. Decisions D-B1..D-B8 approved (master §7). Parent: `PUR-INV-00-MASTER-ROADMAP.md`. It holds the finding
register (§1), lock order (§2.2), invariants (§2.3), migration rules (§2.5), decisions (§5-§7) and outstanding validation
(§8). Paths are relative to the repository root; `M/` = `database/migrations/`, `PA/` = `app/Actions/Procurement/`.

## 1. Frozen scope (36 findings: 26 Tier 1, 10 Tier 2)

**Tier 1 — integrity, blocking acceptance.**
P-01, P-03, P-04, P-05, P-06, P-07, P-08, P-09, P-10, P-11, P-12, P-13, P-14/P-32, P-16, P-18, P-19, P-22, P-24, P-25, P-37;
A-01, A-02, A-03, A-05, A-07.

**Tier 2 — confirmed workflow and UX defects, required unless the owner defers them explicitly.**
P-17 (movement order, scanner chain), P-21, P-26, P-27, P-30, P-33, P-36; A-06, A-08, A-10.

**Excluded (owner-visible mapping in master §1.9):**
- P-02, P-15, A-11 → PUR-03;
- P-28, P-29, P-34 → PUR-05;
- P-35 → INV-02;
- P-38 → PUR-08;
- P-20, P-23 by design;
- P-31, A-09 → POS backlog;
- P-39 → Export Studio backlog;
- A-04 → no defect; the optional DB constraint is an INV-02 decision.

## 2. Baseline and branch
- Start from `origin/staging` after PR #107 merges (D-A1). Proposed branch `fix/pur-02-procurement-integrity` in the
  canonical repository; no worktree.
- Before coding:
  - run `git branch -a` and `git worktree list`;
  - check pending migrations;
  - back up `commerce_erp`;
  - record the staging commit deployed for re-validation (V-10, V-14).

## 3. Delegation model
- Opus: T00, T02, T04, T05, T07, T08, T19, T22 (financial or locking), every review and the integration.
- Sonnet: T01, T03, T06, T09, T10, T11, T13, T14, T15, T16, T17, T18 (implementation, reviewed by Opus).
- Haiku: T12 (small), AR translation strings, T20 and T21 (display fixes), all reviewed.
- One owner per file at a time. T04, T05 and T07 share approval and cancel files, so they form a single Opus stream. Agents
  never execute suites; the owner runs them.

## 4. Design per finding

### 4.1 P-01 / R-24: purchase-order line price
- **Source rule (D-A5).** At creation, each line gets a price from, in order:
  - an explicit `lines[requirement_id].unit_price` (decimal string, ≥ 0, ≤ 4 dp);
  - otherwise the catalogue term (`product_variant_suppliers`) when active, same currency as the PO, quantity ≥
    `minimum_order_quantity` and a multiple of `order_multiple`;
  - otherwise null.

  The source is stored in `price_source` (`manual` | `catalog` | null). The catalogue is a **proposal**: the readiness card
  shows it, with a hint when terms are incompatible. `sales_order_procurements.supplier_unit_cost` is no longer read
  (deprecated, not dropped).
- **Edit.** New `UpdatePurchaseOrderLinePriceAction`, route `PATCH procurement/purchase-orders/{po}/lines/{line}/price`.
  - Requires `procurement.manage` and store membership.
  - Allowed while the PO is not cancelled and no approved supplier-invoice line references the line.
  - Stale guard: `expected_unit_price` compared under lock.
  - Audit `purchase_order_line.price_updated` (old and new value and source).
- **Visibility.** Prices follow the existing PO page visibility. T00 confirms whether `product_cost.view` gates purchase
  prices on procurement pages and keeps that rule.
- **Locks.** PO → PO line; approved invoice lines read `FOR SHARE`.
- **Legacy.** Null prices stay null and show "Prix non renseigné". Report R-14 counts them. No backfill.

### 4.2 P-03: supplier change keeps the requirement orderable
- `ChangeProcurementSupplierAction:57-62` sets `status = SupplierConfirmed` and
  `supplier_availability_status = ConfirmedAvailable`, as `CreateProcurementAction:101-103` does. It keeps clearing
  `supplier_reference` and sets `confirmed_by_user_id`.
- No bulk repair (D-A6):
  - `procurement:diagnose-stranded-requirements {--organization=}` is read-only;
  - `procurement:restore-requirement {id} --organization= --reason= --actor=` (organization explicit since ARCH-FIX-01) restores one requirement in a transaction, with audit
    `procurement.requirement_restored`;
  - the owner decides per id (D-B7).

### 4.3 P-05 / P-06 / A-02: cancellation, close-short, invoice awareness
- **`CancelPurchaseOrderAction`.**
  - Refuses only when a line of **this** PO has `received_quantity > 0` or a non-void invoice line references it.
  - Requirement after cancel: `PartiallyReceived` if its `received_quantity > 0`, otherwise `SupplierConfirmed`.
- **`ClosePurchaseOrderLineRemainderAction`** (`POST …/lines/{line}/close`, `procurement.manage`, reason required).
  - Sets `closed_quantity = quantity − received_quantity`.
  - Refused if the remainder is 0, or if non-void invoiced quantity > received.
  - The requirement's open remainder becomes orderable again.
  - PO `received` when every line has `received + closed = quantity`; `closed_short_at` set.
- **`CancelSalesOrderAction:125-148`.** The blocking condition becomes `received + closed < quantity`.
- **A-02.** `ApproveSupplierInvoiceAction` locks the linked PO and its lines **before** the invoice (lock order). It refuses
  when:
  - the PO is cancelled and any invoice line references its lines;
  - or the invoice supplier or currency ≠ the PO's.
- **Audit.** `purchase_order_line.closed_short`; existing cancel and approve events unchanged.

### 4.4 P-07 / A-01 / A-05: procurement lock order
Target order: sales order → SO line → requirement → PO → PO lines → balance → reservation/allocation.
- **`ReceiveProcurementAction`.**
  - Plain-read the requirement's order and line ids.
  - Lock SO → SO line → requirement → PO (before its lines; today the lines are locked at :301 and the PO at :322) → lines
    → balance → reservation.
  - Repeat the idempotency check as a locking read (the unique index `proc_rcpt_client_op_unique` remains the final guard).
  - Exclude cancelled POs from the locked open slots.
  - Do not re-lock the PO in `refreshPurchaseOrderStatus`.
- **`CancelPurchaseOrderAction`.** Plain-read the order and requirement ids, then lock top-down and re-verify.
- **`CreatePurchaseOrderFromProcurementRequirementsAction::execute`.** Lock orders (sorted) before requirements (sorted),
  and refuse more than one currency (A-05).

### 4.5 P-04: balance lock order
- `InventoryBalanceLocker::lockMany()` sorts by (warehouse_id, product_variant_id) and de-duplicates. Its docblock states
  the order.
- Use it in `TransferInventoryAction:57-69`, `TransferTransitHold:40-71`, `StartSalesOrderCorrectionAction:114-118` and
  `PosDraftLifecycle:326-327`.
- `SyncWooCommerceProductsAction:625-652`: T00 confirms the transaction scope, then the lock moves into the locker.
- Architecture test `InventoryBalanceLockOrderTest`: no `inventory_balances` lock outside the locker (allow-list ratchet).

### 4.6 P-08 / P-09 / A-06: supplier-invoice matching
- **P-08.** Every line referencing a PO line is matched whatever its `cost_nature`. An unlinked expense line on a PO-linked
  invoice gets flag `unlinked_expense_line` (acknowledgement + note). T00 re-verifies the current filter first.
- **P-09.**
  - PO and PO lines are locked `FOR UPDATE` before the invoice (A-02).
  - Other approved invoices' quantities are read `FOR SHARE`.
  - The plain load at `ApproveSupplierInvoiceAction:74` moves after the locks.
  - The 3-attempt transaction stays.
- **A-06.** The duplicate-amount warning requires the same currency.

### 4.7 P-10 / P-13: payment supplier and date
In `RecordFinanceOutgoingPaymentAction`, so that HTTP and MCP paths are both covered:
- Every allocated obligation with a supplier must match the payment supplier. A null payment supplier is derived when
  unique; mixed suppliers are refused. The same applies to the store.
- `payment_date ≤ BusinessTime::today($org)`, using the shape of `ReceiveProcurementAction:139-142`. The reversal date gets
  the same check.
- UI: date picker maximum = business today.
- Report **R-11** lists legacy payments with a supplier mismatch (read-only).

### 4.8 P-11 / P-12: obligations
- `update`: new amount ≥ paid + `FinanceInstrumentCommitmentService::committed($o, null, lock: true)`.
- `cancel`: refused while committed > 0.
- New `assertNotPlanLinked`: plan-linked obligations change only through the plan restructuring action.
- Report **R-12** checks plan Σ = `agreed_total` (read-only).

### 4.9 P-24 / P-25: payment method, account and instruments (D-B4, D-B8)
- **Server guard** in `RecordFinanceOutgoingPaymentAction` and `ManageFinancePaymentInstrumentAction::create`.
  - The account must accept the method: `FinancialAccount::acceptsMethod()`.
  - Mapping reused from the customer side: cash → cash, card → card, bank transfer → bank_transfer, cheque → cheque,
    traite/LCN → bank_transfer, as in `ManageCustomerInstrumentAction::settlementMethod()`.
  - Message: "Ce compte n'accepte pas ce mode de règlement".
- **Direct payment (proposed D-B4).**
  - Methods are limited to cash, card and bank transfer.
  - Cheque and traite are refused in the direct path unless the payment is created by instrument clearing. T00 confirms
    how `clear()` records the payment and tags that internal origin.
  - The payment dialog lists only methods the selected account accepts; the controller adds `accepted_methods` to the
    accounts prop.
  - Choosing Chèque or Traite opens the instrument form.
- **Instrument entry.** Visible to holders of `finance.outgoing_payments.manage` in every finance profile, a presentation
  change compatible with `FinanceExperienceBoundaryTest` (D-B8).
- **Legacy.** Report **R-13** lists payments whose method is not accepted by their account today, with the account's
  `accepted_methods` audit history. No correction without D-B6.

### 4.10 P-14 / P-32 / P-33: stock filters, threshold, labels
- **No warehouse filter.** Availability is computed per variant as Σ(on_hand − reserved) over the organisation's
  **active** warehouses. A LEFT JOIN counts a variant with no balance row as 0, so it appears in "Rupture".
- **Warehouse filter.** Per (variant, warehouse) row.
- **`low_stock`.** `0 < available ≤ threshold`, from organisation policy `inventory_low_stock_threshold` (DECIMAL 19,4,
  default 5.0000) via `PolicyResolver`. The threshold is shown beside the filter and edited on the existing policy page.
- **Labels (P-33).**
  - The per-warehouse sub-list is titled "Disponible par entrepôt", with a tooltip giving physical/reserved.
  - Export column labels are unchanged (Physique/Réservé/Disponible).
  - The simple template's single column header reads "Disponible".
- `InventoryStockReport` shares the query.

### 4.11 P-16: legacy endpoints
- Remove `POST procurement/{id}/order`, `POST procurement/{id}/receive`, the always-failing availability route, their
  controller methods, and `OrderProcurementAction` if unused.
- Stock adjustment requires `operation` and `expected_on_hand`. Move the tests that use the legacy `type` payload to the
  guarded payload, without changing their intent: `InventoryAuthorizationTest:38`, `InventoryOperationTest:93`,
  `SalesAuthorizationTest:57`, `SandboxInventoryTest:43-128`, `TransferRequestEditingTest:503`.

### 4.12 P-17 / A-08: movement order and scanner (A-04 needs no change)
- Movement list ordered by `created_at desc, id desc`.
- Scanner, report-only:
  - chain check `quantity_after(n) = quantity_before(n+1)` per (w,v);
  - the missing-return-movement check covers line-level dispositions (resalable lines under a damaged header, quarantine
    releases), not only `restock` headers (A-08).
- The existing `impossibleQuantities` check already covers reserved > on_hand, so nothing is added for A-04.

### 4.13 P-18: quotation conversion keeps the customer identity (D-B5)
- When `customer_id` is null, conversion passes the quotation's typed identity (`customer_name` and the company, email and
  phone fields if present; T00 lists the quotation columns). `CreateSalesOrderAction` accepts an explicit snapshot when
  there is no customer record.
- When `customer_id` is set, behaviour is unchanged.
- No change to existing orders. SO-000067 is corrected only by the owner (manual edit while draft), never by migration.
- T00 confirms DEV-2/2026's `customer_id` (V-13). If it is not null, the root cause differs and T15 is re-specified before
  coding.

### 4.14 P-19: confirmation feedback
- Both confirm buttons (`Sales/Orders/Show.tsx:760`, `ProcurementReadinessCard.tsx`) pass `onError`, which toasts the first
  message of `order` / `lines` / `procurement`, following the invoice-creation pattern. `preserveScroll` is kept.
- Server refusals are unchanged.

### 4.15 P-21: sourcing remaining quantity
- The request dialog shows and prefills **remaining = shortage − confirmed coverage** (labels "Manquant" for the shortage
  and "Restant à couvrir" for the remainder).
- `SupplierAvailabilityRequestRules::requestedQuantity` defaults to the same remaining quantity. The MCP tool description is
  updated accordingly.
- The partial-issuance and multi-supplier rule is not changed (D-B2, PUR-03).

### 4.16 P-22 / A-07: reachable PO creation
- T00 diagnostic (read-only) on APV-000001: requirement status, quantity vs current shortage, the user's
  `procurement.manage` and store membership, the PO list filters.
- **Fix for A-07** (if confirmed): a requirement smaller than the current shortage stays orderable for its own quantity
  (state `procurement_required` with residual "uncovered" shown). The planner offers a complementary requirement for the
  residue instead of refusing it.
- The readiness card shows why ordering is unavailable (missing permission, not a store member, supplier pending, quantity
  below shortage, already ordered) instead of hiding the action. The button checks store membership the way the POST does.

### 4.17 P-26 / P-27 / P-36 / A-10: payables display
- `FinanceSupplierInstallmentController`: `withCount` after `select`.
- Cancelled obligations:
  - presented remaining 0;
  - an "Annulée" badge on the month page and the plan detail;
  - export rows carry remaining 0 and a status column.
  The stored amounts are unchanged.
- `MonthlySituation.tsx:870` uses `formatBusinessDate`. A sweep of supplier-finance pages replaces raw ISO renders.
- "Prochaine échéance" = MIN(due_date) over obligations with remaining > 0 (A-10).

### 4.18 P-30: return form disposition
`Returns/Create.tsx`:
- the header select is labelled "Disposition par défaut (lignes sans choix)";
- when at least one line overrides it, a "Dispositions par ligne" summary is shown.
Data model unchanged.

### 4.19 P-37: control total persistence
- `ApproveSupplierInvoiceAction` writes `control_total_ttc` = the validated approval value in the status update.
- If a draft value exists and differs from the approval value, approval is refused ("Total de contrôle modifié").
- T00 confirms the `assertTotals` semantics.
- Historical approved invoices without a stored value stay "non conservé". Report **R-14** lists them. No backfill.

### 4.20 A-03: CI coverage
- Verify in T00 that the critical list (`ci.yml:230-235`) still omits the two directories, then add
  `tests/Feature/Procurement tests/Feature/Inventory` to it. This is a blocking job: estimate the runtime from CI history.
- Add the PUR-02 branch to the `hotfix-validation.yml` complete-suite allowlist.
- Wire the new race scripts into `mysql-concurrency`.
- No guard removed or weakened.

## 5. Tasks
| Task | Tier | Content | Main files (ownership) | Model | Order |
|---|---|---|---|---|---|
| T00 | — | Re-verify the DC items (P-08, P-09, P-12, P-17, A-05..A-10). Read-only data checks V-11..V-14. Confirm: `assertTotals`, instrument `clear()`, `product_cost.view` on PO pages, quotation identity columns, sandbox PO tables, WooCommerce lock scope. Post-merge re-validation list (master §1.6) | read-only | Opus | 0 |
| T01 | 1 | Migrations, models, casts, policy resolver key, backup/reset registration | `M/`, `app/Models/PurchaseOrder*`, `PolicyResolver`, `OrganizationBackupSchema` | Sonnet | 1 |
| T02 | 1 | P-01 resolver, store request, price update action and route | `PA/CreatePurchaseOrder…`, new action, `PurchaseOrderController`, `routes/web.php` (procurement block) | Opus | 2 |
| T03 | 1 | P-03 fix, diagnostic and targeted restore commands | `PA/ChangeProcurementSupplierAction`, `app/Console/Commands/` | Sonnet | 2 |
| T04 | 1 | P-05/P-06/A-02 | `PA/CancelPurchaseOrderAction`, new close action, `CancelSalesOrderAction`, `ApproveSupplierInvoiceAction` | Opus | 3 |
| T05 | 1 | P-07/A-01/A-05 | `PA/ReceiveProcurementAction`, `PA/CancelPurchaseOrderAction`, `PA/CreatePurchaseOrder…` | Opus (same stream as T04) | 3 |
| T06 | 1 | P-04 `lockMany`, callers, architecture test | `InventoryBalanceLocker`, transfer, transit, correction and POS files, `tests/Unit/Architecture/` | Sonnet | 2 |
| T07 | 1/2 | P-08/P-09/A-06 | `SupplierInvoiceMatchingService`, `SupplierInvoiceWarnings` | Opus (stream T04) | 4 |
| T08 | 1 | P-10/P-13, R-11 | `RecordFinanceOutgoingPaymentAction`, reverse action, `FinanceReconciliationService` | Opus | 2 |
| T09 | 1 | P-11/P-12, R-12 | `ManageFinanceObligationAction`, reconciliation service | Sonnet | 4 (after T08, T19) |
| T10 | 1/2 | P-14/P-32/P-33 | `InventoryStockQuery`, `InventoryStockController`, `Stock/Index.tsx`, policy page | Sonnet | 2 |
| T11 | 1 | P-16 | `routes/web.php` (legacy lines), `ProcurementController`, `InventoryStockController::adjust`, listed tests | Sonnet | 5 (after T02, T10) |
| T12 | 2 | P-17/A-08 | `InventoryMovementController`, `InventoryIntegrityScanner` | Haiku | 2 |
| T13 | 1 | Procurement UI: PO price column/edit, readiness prices and reasons, close dialog | `Procurement/PurchaseOrders/Show.tsx`, `Sales/Orders/ProcurementReadinessCard.tsx` | Sonnet | 5 |
| T14 | 1 | Tests, race scripts, deterministic lock tests, CI | `tests/**`, `tests/Concurrency/`, `.github/workflows/*` | Sonnet + Opus review | 6 |
| T15 | 1 | P-18 | `app/Actions/Quotations/ConvertQuotationToSalesOrderAction.php`, `CreateSalesOrderAction` | Sonnet | 2 |
| T16 | 1 | P-19 | `Sales/Orders/Show.tsx` (confirm only), readiness card confirm handler | Sonnet (after T13 for the card) | 5 |
| T17 | 2 | P-21 | `Quotations/Sourcing.tsx`, `SupplierAvailabilityRequestRules` | Sonnet | 2 |
| T18 | 1 | P-22/A-07 | `SalesOrderProcurementPlanner`, `CreateProcurementAction`, `SalesOrderController` plan props | Sonnet + Opus review | 3 |
| T19 | 1 | P-24/P-25, R-13 | outgoing payment and instrument actions, `FinanceMonthlySituationController`, `MonthlySituation.tsx` (payment dialog) | Opus | 3 (after T08) |
| T20 | 2 | P-26/P-27/P-36/A-10 | installment controller, obligation calculator, monthly-situation service, `MonthlySituation.tsx` (display), `SupplierInstallment*.tsx` | Haiku → Sonnet | 4 (after T19 on `MonthlySituation.tsx`) |
| T21 | 2 | P-30 | `Returns/Create.tsx` | Haiku | 2 |
| T22 | 1 | P-37, R-14 | `ApproveSupplierInvoiceAction` (stream T04), reconciliation report | Opus | 4 |
| — | — | FR + AR keys for every new string | `resources/js/i18n/translations.ts` (single owner at the end of each wave) | Haiku | 5 |

## 6. Database changes (additive)
1. `purchase_order_lines`:
   - `price_source` varchar(16) NULL;
   - `price_updated_at` timestamp NULL;
   - `price_updated_by_user_id` NULL (composite FK with organisation);
   - `closed_quantity` DECIMAL(19,4) NOT NULL DEFAULT 0, with CHECK `closed_quantity >= 0`;
   - `closed_at` NULL, `closed_by_user_id` NULL, `close_reason` varchar(500) NULL.
2. `purchase_orders.closed_short_at` timestamp NULL.
3. `organizations.inventory_low_stock_threshold` DECIMAL(19,4) NOT NULL DEFAULT 5.0000 (policy column read via `PolicyResolver`).
4. Sandbox mirrors for 1-2 if T00 finds `sandbox_purchase_order*` tables.

No other schema change. P-24, P-25, P-37 and P-18 reuse existing columns. Every migration's `down()` drops only its own
columns.

## 7. Permissions
No new keys:
- `procurement.manage` (price, close, cancel), plus store membership;
- `procurement.receive`;
- `supplier_invoices.approve`;
- `finance.outgoing_payments.manage`, which also gives instrument entry visibility;
- `finance.monthly_situation.manage`;
- the existing policy settings permission for the threshold.

## 8. Automated regression scenarios (to write; owner executes)
| ID | File → scenario | Finding |
|---|---|---|
| RT-01 | `Procurement/PurchaseOrderPricingTest`: catalogue proposal copied only when compatible (currency, MOQ, multiple); explicit wins; source stored | P-01 |
| RT-02 | Same: edit audited; refused after approved invoice; stale refused; other store 403; cross-tenant 404 | P-01 |
| RT-03 | `SupplierInvoiceMatchingTest`: priced line → `price_variance`, not `po_price_missing` | P-01 |
| RT-04 | `SupplierProcurementTest`: after supplier change the requirement is orderable and the PO goes to the new supplier | P-03 |
| RT-05 | Diagnostic command read-only; restore single id audited; idempotent | P-03 |
| RT-06 | Cancel unreceived PO when the requirement is partly received elsewhere → `partially_received` | P-05 |
| RT-07 | Close-short: closed quantity, PO received, `closed_short_at`, SO cancel allowed; refusals (zero remainder, invoiced > received) | P-05 |
| RT-08 | PO cancel refused with draft / approved invoice line | P-06 |
| RT-09 | Approval refused on cancelled PO and on supplier/currency mismatch | A-02 |
| RT-10 | Unlinked expense line requires acknowledgement | P-08 |
| RT-11 | Duplicate warning ignores other-currency invoices | A-06 |
| RT-12 | Payment supplier mismatch, derived supplier, mixed suppliers, store mismatch | P-10 |
| RT-13 | Future payment and reversal dates refused; today accepted (HTTP and action) | P-13 |
| RT-14 | Reduce below paid + committed refused; cancel with issued instrument refused; allowed after instrument cancel | P-11 |
| RT-15 | Plan-linked obligation update/cancel refused; plan restructure works | P-12 |
| RT-16 | Method not accepted by account refused (payment and instrument); traite maps to bank transfer | P-24 |
| RT-17 | Direct cheque/traite refused; instrument clearing records the payment | P-25 |
| RT-18 | `InventoryStockQueryTest`: W1 10 / W2 0 under all warehouses = in stock only; no balance row = rupture; inactive warehouse ignored | P-14 |
| RT-19 | Low stock uses the policy threshold on variant totals (9–20 not low at threshold 5; 7 not low; 2 + 3 low) | P-32 |
| RT-20 | Stock page props expose physical, reserved, available and threshold labels | P-33 |
| RT-21 | Legacy routes 404/405; adjustment without `operation` 422; migrated tests keep intent | P-16 |
| RT-22 | Movement pagination stable with equal `created_at` | P-17 |
| RT-23 | Scanner chain break reported without writes | P-17 |
| RT-24 | Scanner detects missing movement for a resalable line under a damaged header | A-08 |
| RT-25 | `InventoryBalanceLockOrderTest` architecture ratchet | P-04 |
| RT-26 | Consolidated PO with two currencies refused | A-05 |
| RT-27 | `QuotationConversionTest`: typed customer identity preserved when `customer_id` null; customer record unchanged when set | P-18 |
| RT-28 | Frontend (Vitest): confirm failure toasts the server message | P-19 |
| RT-29 | `QuotationSupplierSourcingTest`: default requested quantity = remaining after partial confirmation; dialog shows remaining (Vitest) | P-21 |
| RT-30 | Requirement smaller than the shortage is orderable; complementary requirement allowed | A-07/P-22 |
| RT-31 | Readiness props give the reason when ordering is unavailable (permission, store, pending, ordered) | P-22 |
| RT-32 | `FinanceSupplierInstallmentPageTest`: obligations count present | P-26 |
| RT-33 | Cancelled obligation presented remaining 0 on page and exports; stored amount unchanged | P-27 |
| RT-34 | Next due ignores fully paid obligations; date formatted DD/MM/YYYY (Vitest) | P-36/A-10 |
| RT-35 | Return create form: header labelled as default; per-line summary (Vitest) | P-30 |
| RT-36 | `SupplierInvoiceApprovalTest`: control total stored at approval; differing draft value refused; legacy null untouched | P-37 |
| RT-37 | Deterministic lock-order tests (MySQL-only, `DB::listen` recorder) for receive, PO cancel, SO cancel, invoice approval, transfer | A-01/A-02/P-04/P-07 |
| RT-38 | Existing suites unchanged: Procurement, Inventory, Finance, Sales, Quotations, Pos, Returns, Unit/Architecture, Sandbox, Frontend | regression |

## 9. MySQL concurrency
| Script (`tests/Concurrency/`) | Race | Invariants |
|---|---|---|
| `procurement_receipt_vs_po_cancel_race.php` | N receivers vs 1 canceller on one PO line | no receipt on a cancelled PO; I-3; deadlock counter unchanged |
| `procurement_receipt_vs_sales_cancel_race.php` | receive vs SO cancellation (A-01) | exactly one wins coherently; I-2 |
| `inventory_transfer_vs_confirm_race.php` | transfers (2 variants × 2 warehouses) vs confirmations | no deadlock; I-1, I-2 |
| `supplier_invoice_po_line_approval_race.php` | two invoices on one PO line, plus PO cancel (A-02) | second sees first; no approval on a cancelled PO |
| `finance_obligation_cancel_vs_instrument_race.php` | obligation cancel vs cheque issue | never cancelled with a live instrument |

Run each with `php tests/Concurrency/<script>.php --database=commerce_erp_dev_test` (local MySQL `*_test` only). In CI they
run in `mysql-concurrency`. RT-37 complements them deterministically.

## 10. Manual browser acceptance (owner; FR, then AR spot-check; light and dark; desktop and mobile width)
| ID | Steps | Expected | Failure |
|---|---|---|---|
| UAT-02-01 | Catalogue 120 MAD, MOQ 1; SO shortage → requirement → create PO | line 120.00, source "Catalogue" | empty price |
| UAT-02-02 | Catalogue MOQ 10, order 4 | no proposal; hint "conditions incompatibles"; manual price possible | catalogue price applied |
| UAT-02-03 | Edit price; save again from a stale second tab | first saved and audited; second refused | overwrite |
| UAT-02-04 | Approve an invoice on the line, then edit the price | refused | edit allowed |
| UAT-02-05 | Change requirement supplier → create PO | PO for the new supplier | stuck requirement |
| UAT-02-06 | PO 10, receive 6, "Solder le reliquat" | PO received, 4 closed, SO cancel no longer blocked by it | — |
| UAT-02-07 | Cancel PO with a draft supplier invoice linked | refused | allowed |
| UAT-02-08 | Approve a draft invoice whose PO was cancelled | refused | approved |
| UAT-02-09 | Payment for supplier A on supplier B's obligation (crafted request) | refused | accepted |
| UAT-02-10 | Payment dated tomorrow | refused; picker max today | accepted |
| UAT-02-11 | Cash-only account: payment dialog methods | only Espèces offered; crafted Virement refused | Virement accepted |
| UAT-02-12 | Choose Chèque in the payment dialog | instrument form opens; issue → present → clear records the payment | immediate payment |
| UAT-02-13 | Manual obligation with issued cheque → cancel / reduce | refused | accepted |
| UAT-02-14 | Edit one obligation of an installment plan from the month page | refused, link to plan | accepted |
| UAT-02-15 | ECH plan list | "3 échéance(s)" | "null" |
| UAT-02-16 | Cancelled obligation | "Annulée", remaining 0, excluded from totals, export row consistent | "Reste 120" |
| UAT-02-17 | Supplier summary "Prochaine échéance" | DD/MM/YYYY; first unpaid due date | ISO / paid date |
| UAT-02-18 | Approve an invoice typing the control total only in the dialog | detail shows the stored control total | "non conservé" |
| UAT-02-19 | Stock, all warehouses: W1 10 / W2 0; product with no balance; threshold changed to 12 | correct Rupture/Bas lists; threshold displayed | product in both lists |
| UAT-02-20 | Stock grid per-warehouse sub-list vs export full template | labelled "Disponible par entrepôt"; export shows Physique/Réservé/Disponible | ambiguous labels |
| UAT-02-21 | Quotation without customer record but typed name → convert | SO shows the typed name, not "Client comptoir" | identity lost |
| UAT-02-22 | Confirm SO with an unreceived requirement | toast "Approvisionnement non réceptionné…", stays draft | silent |
| UAT-02-23 | Quotation line 10, supplier confirms 6 → new request | dialog: Manquant 10, Restant 4, prefilled 4 | prefilled 10 |
| UAT-02-24 | Requirement 6 for a shortage of 10 → readiness card | order 6 possible; complementary requirement for 4 offered | no action |
| UAT-02-25 | Restricted user / non-member of the store on readiness card and PO page | explicit reason shown; direct POST 403 | hidden without reason |
| UAT-02-26 | Return create: header "Vendable", one line "Quarantaine" | header labelled default; per-line summary | ambiguity |
| UAT-02-27 | Arabic RTL and dark mode on PO page, close dialog, payment dialog, stock filters, refusals | translated, mirrored, readable | missing keys |

Downstream checks after UAT: movements and reservations consistent (scanner clean apart from known V-12); reports
R-11..R-14 reviewed by the owner.

## 11. Reconciliation after deployment
- I-1..I-5.
- Per PO line, `received + closed ≤ quantity`.
- Read-only reports:
  - **R-11** payment/obligation supplier coherence;
  - **R-12** plan totals;
  - **R-13** payment method vs account (with `accepted_methods` audit history);
  - **R-14** approved invoices without a stored control total, and PO lines without price.
- Scanner chain and return-coverage checks.

Each report is evidence for the owner's decisions (D-B6, D-B7). None of them modifies data.

## 12. Migration and recovery
- Three additive migrations (§6), sandbox mirrors if they apply.
- No data migration.
- Remediations are per record and owner-approved: stranded requirements, SO-000067 customer, legacy method mismatches.
- Rollback: revert the merge, then `migrate:rollback --step=3` while the new columns hold no needed data; otherwise keep the
  columns and revert the code.
- Local: check pending migrations, back up `commerce_erp`, then migrate with the Laragon PHP path.

## 13. Definition of Done
1. Every Tier 1 and Tier 2 finding is fixed at the root cause, or dropped or deferred by T00 / the owner with a written reason.
2. No validation weakened, no test disabled, no architecture exception added beyond the new lock-order ratchet.
3. RT-01..RT-38 written; 5 race scripts; MySQL critical job covers Procurement and Inventory; PUR-02 branch on the
   complete-suite allowlist.
4. Opus has reviewed every delegated diff. Lock order is documented in `commercial-policies/ARCHITECTURE.md`.
5. FR + AR keys, RTL, responsive and dark mode on every changed screen; DD/MM/YYYY dates; owner-run `tsc` and build clean.
6. Handover A–D per CLAUDE.md with exact commands and UAT-02-01..27, ending `IMPLEMENTATION COMPLETE — AWAITING USER VALIDATION`.
7. Owner test and UAT results analysed. Push, PR, merge and deployment only on explicit authorisation.
