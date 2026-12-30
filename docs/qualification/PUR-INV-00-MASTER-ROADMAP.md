# PUR & INV — Master architecture and implementation roadmap (scope freeze, revision 2)

Planning document. No application code, database, branch, worktree, test or CI file was changed or executed to produce it.
Companion: `docs/qualification/PUR-02-IMPLEMENTATION-SPEC.md`. Sources:
- `docs/qualification/PUR-01-PROCUREMENT-INVENTORY-AUDIT.md` — source-code audit, P-01..P-17;
- consolidated functional browser audit supplied by the owner — P-18..P-39, verified scenarios, outstanding validation;
- seven Sonnet investigations (infrastructure; PUR-02 fix sites; sales/POS, finance and inventory tracing of P-18..P-39),
  each reviewed by Opus, who re-read the code for every item marked **verified**.

Paths are relative to the repository root; `M/` = `database/migrations/`.

Revision 2 (2026-12-25): integrates P-18..P-39 and their code tracing, re-reviews A-01..A-06, adds A-07..A-11, adopts the
owner's recommended architectural defaults (§5), and freezes the PUR-02 scope.

## 0. Baseline and starting point

| Item | State on 2026-12-25 (re-checked) | Consequence |
|---|---|---|
| `origin/staging` | `02680e1` (PR #106 merge), unchanged | — |
| `origin/main` | `0910686`; staging 45 commits ahead | Phase 1 promotion still pending |
| PR #107 `fix/uat-03-financial-integrity` | **Merged** into staging as `90ff7c7` (verified 2026-12-25); head was `de77786` | It changes `SalesOrderProcurementPlanner` (coverage counts, FIX-04), returns Show page (P-30) and customer instruments; nothing else in procurement, inventory or supplier finance |
| Browser audit baseline | Executed before PR #107 was merged; deployed commit of that session **not recorded** (outstanding V-10) | Every finding was traced on `de77786` (= staging + PR #107). Only P-30 is touched by PR #107; P-22 depends on the planner that PR #107 changed. Both are re-validated after the merge (§1.6) |

**Starting point (approved).** Branch `feat/procurement-inventory-lifecycle` created from `origin/staging` = `90ff7c738949b926e84408b1512a25adb5e9128f` (PR #107 merged); all Block A/B/C work lands on this one branch. Original rule: PUR-02 branches from `origin/staging` **after PR #107 is merged**. This is the adopted default and is
not changed while the PR stays open. Never start from `main`.

## 1. Finding register

### 1.1 Status vocabulary (kept distinct throughout)
| Code | Meaning |
|---|---|
| **VC** | Verified code defect: Opus confirmed the root cause in code (not executed) |
| **RC** | Runtime-confirmed: observed in the browser audit |
| **RC+VC** | Observed at runtime **and** root cause confirmed in code |
| **DC** | Defect candidate: plausible, reported by an investigator or needs MySQL/runtime to confirm |
| **MF** | Missing functionality (MF-UI = backend exists, no UI; BO = backend only) |
| **UX** | Usability or labelling gap; behaviour correct |
| **BD** | Behaviour by design: code, comment and/or test show intent; owner may still change the rule |
| **BV** | Blocked/outstanding validation: QA data, environment, coverage, manual, or deployment |
| **DD** | Design decision required from the project owner |

### 1.2 P-01..P-17 — source-code audit (re-reviewed on `de77786`)
| ID | Sev. | Summary | Status | Phase |
|---|---|---|---|---|
| P-01 | HIGH fin. | PO lines never priced (`CreatePurchaseOrderFromProcurementRequirementsAction.php:173`; `supplier_unit_cost` never written) | VC | **PUR-02** (T02) |
| P-02 | HIGH scope | Purchasing sales-order-only (NOT NULL SO FKs; receipts require reservation) | VC | **PUR-03** |
| P-03 | HIGH | Supplier change strands the requirement in `pending_supplier` | VC | **PUR-02** (T03) |
| P-04 | MED | Balance lock-order inversion, transfer (variant, warehouse) vs confirmation (warehouse, variant) | VC (deadlock not reproduced) | **PUR-02** (T06) |
| P-05 | MED | Unreceived PO not cancellable when requirement partly received elsewhere; no close-short | VC | **PUR-02** (T04) |
| P-06 | MED | PO cancellation ignores linked supplier invoices | VC (no invoice check in `CancelPurchaseOrderAction:43-61`) | **PUR-02** (T04) |
| P-07 | MED | Receipt vs PO-cancel: plain read before locks; requirement→PO vs PO→requirement | VC order inversion (`ReceiveProcurementAction:100,301,322` vs `CancelPurchaseOrderAction:44,51`); race DC | **PUR-02** (T05) |
| P-08 | MED fin. | Matching ignores expense-nature lines on a PO-linked invoice | DC (T00 re-verify) | **PUR-02** (T07) |
| P-09 | MED fin. | Concurrent approvals on one PO line both read "not invoiced" | DC (MySQL) | **PUR-02** (T07) |
| P-10 | MED fin. | Payment supplier never compared with obligation supplier | VC; server-side confirmed missing by finance tracing; runtime BV (V-5) | **PUR-02** (T08) |
| P-11 | MED fin. | Obligation with issued instrument can be cancelled/reduced below committed | VC | **PUR-02** (T09) |
| P-12 | MED | Plan-linked obligation editable alone (Σ ≠ `agreed_total`) | DC | **PUR-02** (T09) |
| P-13 | MED | Future payment dates accepted (`['required','date']` + period check only) | VC (finance tracing + Opus); runtime BV | **PUR-02** (T08) |
| P-14 | MED | Stock filters per balance row; variants without balance rows missing; low-stock threshold hard-coded at 5 | **RC+VC** (browser: "Rupture" includes in-stock products) | **PUR-02** (T10) |
| P-15 | design | Store scoping inconsistent | DD → default adopted (§5 D-A2), applied in PUR-03 | **PUR-03** |
| P-16 | LOW | Legacy endpoints without idempotency (no UI caller) | VC | **PUR-02** (T11) |
| P-17 | LOW | Movement order without tie-break; scanner checks only latest `quantity_after`; manual obligation duplicates invoice payable; PO currency from sales order | DC | PUR-02 (order, scanner); PUR-03 (currency); PUR-08 (duplicates) |

### 1.3 P-18..P-39: browser audit and code tracing
"Browser" = the owner's classification; "Code" = this turn's tracing on `de77786`.
| ID | Finding (short) | Browser | Code verdict and evidence | Status | Phase |
|---|---|---|---|---|---|
| P-18 | Quotation conversion loses the customer (DEV-2/2026 → SO-000067 "Client comptoir") | RC | Conversion passes only `customer_id` (`ConvertQuotationToSalesOrderAction.php:104-109`). The order snapshot is built only from that Customer (`CreateSalesOrderAction.php:109`), so a quotation with a typed `customer_name` and null `customer_id` loses its identity. Data check pending: is DEV-2's `customer_id` null? (T00) | **RC+VC** (mechanism) | **PUR-02** (T15) |
| P-19 | Order confirmation fails silently | RC | Confirm button `router.post(...)` without `onError` (`Sales/Orders/Show.tsx:760`; same in `ProcurementReadinessCard.tsx`). Refusals are `ValidationException`s (`order`/`lines`/`procurement`) that the page never renders; the shell toasts flash only. Probable refusal for SO-000067: "Approvisionnement non réceptionné" (by design) | **RC+VC** | **PUR-02** (T16) |
| P-20 | Procurement need on an unconfirmed order | observed | Intended: `CreateProcurementAction` requires Draft; conversion derives requirements on the draft; tests `SalesOrderProcurementRequirementTest:220-265` | **BD** (owner confirms, D-B1) | none (documented) |
| P-21 | "Manquant 10" vs "Restante 4" | RC | Dialog shows/prefills `sourcing.shortage` and ignores the confirmed 6 (`Quotations/Sourcing.tsx:~602,~730`); server default `SupplierAvailabilityRequestRules::requestedQuantity` = full shortage. Partial supplier answers alone never resolve a line (by design) | **RC+VC** (inconsistency); partial issuance rule **DD** (D-B2) | **PUR-02** (T17); split-supplier sourcing A-11 → PUR-03 |
| P-22 | PO creation unreachable for APV-000001 | UI blocker | Only entry is the readiness card: needs a line in `procurement_required`, a supplier and `procurement.manage`; the POST also needs store membership, which the button does not check. Candidate root cause **A-07** (requirement smaller than the current shortage → line `unresolved`, no way to order or add a second requirement). Other causes: permission, `pending_supplier` (P-03), legacy `ordered` without PO | RC (UI) + cause **DC** | **PUR-02** (T00 diagnostic, T18) |
| P-23 | Zero-stock "Sur commande" sale warns without blocking | decision | Intended: `PosProductCard.tsx:~37-42`; finalisation blocks uncovered stock (`PosCartStockGuard`, `CreatePosSaleAction.php:94`); not configurable | **BD** (D-B3) | none unless the owner changes the rule (then POS backlog) |
| P-24 | Payment method / account incompatibility (DSP-000003..6 Virement on cash-only QA Caisse; Traite on an incompatible bank account) | high candidate | Supplier side never calls `FinancialAccount::acceptsMethod()` (`RecordFinanceOutgoingPaymentAction`, `ManageFinancePaymentInstrumentAction`: no reference, verified). UI does not receive `accepted_methods` and lists every method. The customer side enforces it (`RecordPaymentAction.php:178`, `ManageCustomerInstrumentAction.php:91`, mapping LCN→bank transfer). `accepted_methods` is editable at any time, with audit; whether QA Caisse changed after DSP-3..6 → audit log (V-11) | **VC** (enforcement missing); history **BV** | **PUR-02** (T19) |
| P-25 | Supplier cheque/LCN lifecycle inaccessible | UI gap | A direct payment with Chèque/Traite posts an immediate payment with no instrument, number or maturity, bypassing commitment tracking. The lifecycle exists (`ManageFinancePaymentInstrumentAction`, routes `web.php:958-961`) but its entry is gated by finance-profile feature `fin.closing.supplier_instruments` (Standard/Advanced) | **VC** (bypass) + MF-UI | **PUR-02** (T19, D-B4) |
| P-26 | "null échéance(s)" on ECH-2026-000001 | RC | `withCount('obligations')` then `select(...)` discards the count (`FinanceSupplierInstallmentController.php:36-37`, verified) | **RC+VC** | **PUR-02** (T20) |
| P-27 | Cancelled OBL-2026-000006 shows "Reste 120" | RC | `remaining = planned − paid` ignores `cancelled_at` (`FinanceObligationCalculator::values`, `FinanceMonthlySituationService` present/presentExport); totals exclude it correctly; Excel/Export Studio rows also carry the amount | **RC+VC** (display/export) | **PUR-02** (T20) |
| P-28 | Quarantine not visible in stock overview | MF | No condition aggregation in stock screen/query/export; `ReturnConditionStock::balances()` exists, unused | **MF** | **PUR-05** |
| P-29 | Write-off without stock-journal entry | gap | By design: quarantine is outside on_hand; write-off writes a `written_off` condition row plus audit, never a movement. The condition ledger is visible only per return line (50 rows) | **BD** (no artificial movement) + UX (ledger view) | **PUR-05** |
| P-30 | Header "Vendable" vs line "Quarantaine" | UX candidate | Header disposition is a fallback for lines without override and is used by exchanges and the scanner; PR #107 fixed the Show page; the Create form still shows a header value that lines override | **UX** (partly fixed by PR #107; re-validate) | **PUR-02** (T21) |
| P-31 | Transient "Bad Gateway" on POS increment | unverified | The 502 is likely environmental. Quantity PATCH is absolute and serialised, latest wins (safe). Gaps: raw body in the toast; no cart refetch after failure; add-product POST without idempotency (**A-09**) | **BV** (environment) + DC (A-09) | **POS backlog** (outside PUR/INV) |
| P-32 | Inconsistent low-stock filter | RC | Same root cause as P-14: per-warehouse-row `0 < on_hand−reserved ≤ 5` while the grid shows totals (`InventoryStockQuery.php:39-49`, verified); threshold invisible | **RC+VC** (= P-14) | **PUR-02** (T10) |
| P-33 | Warehouse quantity ambiguity (grid available vs export physical) | RC (labelling) | Grid per-warehouse sub-list shows **available** only; export full/raw templates show physical, reserved and available, the simple template only available (`ExportConfig.php:143-176`) | **UX** | **PUR-02** (T10) |
| P-34 | Movement journal lacks before/after, reason, source links | RC (UI) | Payload already contains them; the page shows `reference ?? reason` (`Movements/Index.tsx:61`); the export lacks a source reference column | **UX** (= R-14) | **PUR-05** |
| P-35 | No historical-date inventory | MF | No as-of logic in inventory services or exports | **MF** | **INV-02** |
| P-36 | ISO date on "Prochaine échéance" | RC | Raw `row.next_due_date` (`MonthlySituation.tsx:870`); the shared `formatDate` is not used. Related **A-10** | **RC+VC** | **PUR-02** (T20) |
| P-37 | "Total de contrôle non conservé" on FAF-2026-000002 | legacy suspected | **Not legacy.** The column exists since table creation; approval validates the dialog's `control_total_ttc` but the status update never writes it (`ApproveSupplierInvoiceAction.php:89,113-127`, verified). Every invoice whose control total was typed only at approval shows the message. Historical rows must **not** be backfilled | **VC** (current defect); historical rows stay as they are | **PUR-02** (T22) |
| P-38 | No supplier-invoice PDF/print/email | MF | No template, route or button; accountant package has no supplier documents | **MF** | **PUR-08** |
| P-39 | Stale stock-export title | observation | By design: `ExportPreference` remembers the last configuration (title included) on every preview and download; templates reset it | **BD** + UX (no "remembered configuration" cue) | **Export Studio backlog** (outside PUR/INV) |

### 1.4 A-01..A-11 — additional source-code findings
| ID | Summary | Evidence | Status | Phase |
|---|---|---|---|---|
| A-01 | Receipt locks requirement → PO lines → PO → **sales order**; SO cancellation locks sales order → requirements | `ReceiveProcurementAction:100,146`; `CancelSalesOrderAction:125-148` | VC (re-read on `de77786`; PR #107 does not touch either file) | PUR-02 (T05) + deterministic lock test |
| A-02 | Invoice approval never re-checks the linked PO (status, supplier, currency) | `ApproveSupplierInvoiceAction` (no PO reference) | VC | PUR-02 (T04) + deterministic lock test |
| A-03 | The **critical** MySQL job (blocking, in `ci-gate`) omits `tests/Feature/Procurement` and `tests/Feature/Inventory` (36 test files). The **complete** MySQL suite (`hotfix-validation.yml` `mysql-full`) includes them but runs only for an allowlist of branches (PR #107 and the staging→main release included) and is not a required gate. No race script covers procurement receipt, PO cancel or transfer vs confirm | `ci.yml:230-235,611`; `hotfix-validation.yml:33` | VC, refined: gap in the blocking gate, partly mitigated | PUR-02 (T14) |
| A-04 | `reserved ≤ on_hand` is not a DB constraint. It **is** enforced on every write path (reserve/increase check availability; adjustments, manual remove and transfers refuse to go below reserved) and **detected** by the scanner (`InventoryIntegrityScanner::impossibleQuantities`, `reserved − on_hand > tolerance`, verified) and by `ReconcileReservedBalanceAction` (`exceeds_on_hand`). No legitimate workflow found that makes reserved exceed on_hand; transit holds are ordinary reservations inside on_hand | `InventoryReservationManager.php:26-243`; scanner `:280-283` | Reclassified: **no defect**; DB constraint is **DD** (D-C3) after a data scan | INV-02 hardening (optional) |
| A-05 | `forSalesOrder` locks order → requirements, `execute()` requirements → orders; consolidated `execute()` does not require one currency | `CreatePurchaseOrder…:76-90,153,226-231` | DC | PUR-02 (T05) |
| A-06 | Duplicate-invoice warning compares `total_ttc` without currency | `SupplierInvoiceWarnings:28-61` | DC | PUR-02 (T07) |
| A-07 | Requirement smaller than the current shortage leaves the line `unresolved`: it cannot be ordered from the card, derivation is skipped and a second requirement is refused | `SalesOrderProcurementPlanner::linePlan` (`$state` match), `CreateProcurementAction` uniqueness | DC (likely P-22 cause) | PUR-02 (T18) |
| A-08 | The integrity scanner checks for a missing return movement only on returns whose **header** disposition is `restock`; resalable lines under a damaged header and quarantine releases are not checked | `InventoryIntegrityScanner.php:193` | DC | PUR-02 (T12) |
| A-09 | POS add-product POST has no idempotency key; a 502 after commit followed by a re-click double-counts | `PosController::storeDraftLine:588-616` | DC | POS backlog |
| A-10 | Supplier summary "next due" = MIN(due_date) over non-cancelled rows, **fully paid ones included** | `FinanceMonthlySituationService.php:312` | DC | PUR-02 (T20) |
| A-11 | Order conversion derives a requirement only if **one** supplier confirmed the whole uncovered quantity; a 6 + 4 split across suppliers resolves the quotation but leaves the order line unresolved | `SalesOrderProcurementPlanner::linePlan` `$candidate` | DC; multi-supplier rule **DD** (D-B2) | PUR-03 |

### 1.5 Runtime evidence that confirms existing behaviour (browser audit, before PR #107)
- Supplier finance: standalone invoice → obligation → split settlement (30 + 90); 1 000 obligation paid 300 + 700; reversal
  of 700 restores 300 paid / 700 outstanding; 3 × 1 000 installment plan; cancelled obligations excluded from totals; net
  outflow 470; QA Caisse closing 52 000; no duplicated payments or totals. UI blocked an overpayment of 800 against 700. The
  server refusal is confirmed in code (`RecordFinanceOutgoingPaymentAction`, `$available` with commitments) and in
  `finance_outgoing_overpayment_race.php`; runtime server-side validation remains outstanding (V-5).
- Inventory: PUR01D1-SKU-A identity `10 = 7 + 2 kept by customer + 1 written off`. PUR01D1-SKU-B: adjustments and transfer,
  total 20 preserved. Global physical 253, reserved 20, available 233. These support I-1/I-2 (§2.3).
- Pre-existing anomaly SO-000007 / QA-ACC-010: one uncovered unit (`CommitmentCoverage`, "Commande non couverte" — a
  commitment without stock protection, not reserved > on_hand). The current reservation code refuses the historical cause
  (incident 2026-11-19). UAT-FIX-03 FIX-04 lists it as pending diagnostic. Not corrected; outside PUR scope; tracked V-12.

### 1.6 Re-validation after PR #107 merge (before PUR-02 coding)
P-22 (planner coverage changed by FIX-04), P-30 (Show page fixed), P-19 (confirm path, which gained `$settledAtCheckout`),
P-21 and P-14/P-32 (unchanged code, confirm on the new deployment). Record the deployed commit (V-10).

### 1.7 Functional gap comparison (browser "missing or partial" list vs code)
| Gap | Code status | Phase |
|---|---|---|
| Independent purchase requests / supplier orders | MF (P-02) | PUR-03 |
| Stock replenishment purchasing | MF (`ShowroomReplenishmentPlanner` = internal transfers only) | PUR-03 |
| Purchasing new products | MF (workaround via out-of-stock article) | PUR-03 |
| RFQ and quotation comparison | MF (availability requests only) | PUR-04 |
| Purchasing approval, PDF, communication, attachments, revisions | MF | PUR-03 (approval), PUR-04 |
| Goods-receipt header, substitutions, reversals | MF | PUR-05 |
| Supplier returns and credit notes | MF | PUR-07 |
| Supplier advances | MF | PUR-08 |
| Multi-invoice payment UI | **BO** (action accepts 100 allocations) | PUR-08 |
| Supplier ledger, aging, statements | MF (balances report and month buckets only) | PUR-08 |
| Supplier cheque/LCN lifecycle | Implemented, but **UI access gated** by the finance profile; direct path bypasses it (P-25) | PUR-02 |
| Purchase-cost history, historical valuation | MF | PUR-06, INV-02 |
| Count sessions, annual inventory reporting | MF | INV-01, INV-02 |
| Supplier invoice and installment exports | MF (only `supplier_obligations` by month, `supplier_balances`, `disbursements`) | PUR-08 |
| Purchasing and valuation documents in the accounting dossier | MF (package covers customer documents only) | PUR-08, INV-02 |

### 1.8 Additional requirements R-01..R-24 (from the business brief; not findings)
| ID | Requirement | Phase |
|---|---|---|
| R-01 | Stock-replenishment and direct purchases without a sales order | PUR-03 |
| R-02 | New-product acquisition (draft product from a purchase line, validated before receipt) | PUR-03 |
| R-03 | Reorder point / min-max per variant × warehouse; replenishment proposals | PUR-03 |
| R-04 | PO draft, **configurable** approval thresholds, segregation, header totals, VAT, discount, freight, supplier currency | PUR-03 |
| R-05 | Supplier incoming quantity visible beside physical/available | PUR-03 |
| R-06 | Supplier duplicate prevention (ICE, normalised name) | PUR-03 |
| R-07 | RFQ with immutable supplier quotations and comparison | PUR-04 |
| R-08 | PO revisions as immutable snapshots; PDF; e-mail/WhatsApp; communication log | PUR-04 |
| R-09 | Purchasing attachments and archive | PUR-04 |
| R-10 | Goods-receipt header (GRN) | PUR-05 |
| R-11 | Accepted / quarantine / rejected quantities; unavailable lines; documented short-close | PUR-05 |
| R-12 | Approved substitutions without overwriting the ordered line | PUR-05 |
| R-13 | Receipt reversal by compensating movements | PUR-05 |
| R-14 | Movement traceability UI (P-34) and condition-ledger view (P-29); quarantine in stock overview (P-28) | PUR-05 |
| R-15 | Effective date `occurred_at` on movements | PUR-05 (column), INV-02 (use) |
| R-16 | Unit cost on movements; valuation; cost history; unknown ≠ zero cost | PUR-06 |
| R-17 | Supplier returns, credit notes, allocation | PUR-07 |
| R-18 | Advances, multi-invoice payment UI, aging, statement, purchase journal, purchase VAT, supplier-invoice and installment exports, supplier-invoice fiche PDF (P-38), accountant dossier | PUR-08 |
| R-19 | Count sessions, freeze or cut-off, blind count, recount, approval, posting | INV-01 |
| R-20 | Period snapshots, valuation as of date (P-35), annual identity, year-over-year categories | INV-02 |
| R-21 | Inventory period closure | INV-02 |
| R-22 | Every new table: composite tenant FK, backup schema, reset registry, sandbox decision, audit | all |
| R-23 | Organisation-level supplier-invoice activation, backward compatible with the global flag | PUR-03 |
| R-24 | Visible source of every proposed price (catalogue, quotation, manual) and override audit | PUR-02 (basic), PUR-04 (quotation) |

### 1.9 Phase allocation summary
| Phase | Findings | Requirements |
|---|---|---|
| PUR-02 | P-01, P-03..P-14, P-16, P-17 (part), P-18, P-19, P-21, P-22, P-24..P-27, P-30, P-32, P-33, P-36, P-37; A-01..A-03, A-05..A-08, A-10 | R-24 (basic) |
| PUR-03 | P-02, P-15, P-17 (currency), A-11 | R-01..R-06, R-23 |
| PUR-04 | — | R-07..R-09, R-24 |
| PUR-05 | P-28, P-29, P-34 | R-10..R-15 |
| PUR-06 | — | R-16 |
| PUR-07 | — | R-17 |
| PUR-08 | P-17 (duplicates), P-38 | R-18 |
| INV-01 | — | R-19 |
| INV-02 | P-35; A-04 (optional constraint) | R-20, R-21 |
| Documented, no task | P-20 (BD), P-23 (BD) | — |
| Outside PUR/INV | P-31 + A-09 (POS backlog), P-39 (Export Studio backlog) | — |

## 2. Cross-cutting architecture

### 2.1 Inventory quantity states
| State | Representation | Rule |
|---|---|---|
| Physical on hand | `inventory_balances.on_hand` (DECIMAL 19,4, CHECK ≥ 0) | Changes only through `inventory_movements` in the same transaction |
| Reserved | `inventory_balances.reserved` = Σ active `inventory_reservations`: sales allocations, transfer transit holds, supplier-receipt earmarks, POS add-items | Enforced ≤ on_hand by every writer; detected by scanner (A-04) |
| Available | `on_hand − reserved` | Derived only. Labelled "Disponible" everywhere (P-33) |
| In transit (inter-warehouse) | Source-side reservation from shipment to reception | Counted once, at the source |
| Incoming from supplier | Σ open PO remainders (quantity − received − closed) | Derived, never in on_hand (PUR-03) |
| Quarantine / damaged | `inventory_condition_movements`, outside on_hand | Shown separately (P-28, PUR-05); write-off never creates an on_hand movement (P-29) |

### 2.2 Canonical lock order (ERP-wide; to be written into `docs/qualification/commercial-policies/ARCHITECTURE.md`)
Acquire in this order, ascending primary key within each level, skipping unneeded levels. Never lock a higher level after
a lower one in the same transaction.
1. Sales orders
2. Sales-order lines
3. Procurement requirements
4. Purchase orders
5. Purchase-order lines
6. Goods-receipt headers (PUR-05)
7. Supplier invoices
8. Supplier
9. Inventory balances, ordered by (warehouse_id, product_variant_id), through `InventoryBalanceLocker::lockMany()`
10. Reservations and allocations
11. Inventory cost state (PUR-06)
12. Count sessions (INV-01)
13. Finance, in the existing order: customer credit terms, invoices, allocations, payment; obligations by id, instruments, account
14. Number sequences (`LockedRow`), last

Rules:
- (a) No decision read before the first lock. A fast-path idempotency lookup is repeated as a locking read, or left to the
  unique index.
- (b) Under REPEATABLE READ, every read that feeds a decision after locking is `FOR UPDATE` or `FOR SHARE`.
- (c) From a lower-level entry point, read the higher-level ids plainly, lock top-down, then re-verify the relation.
- (d) Deadlock retry only where every side effect is inside the transaction.
- (e) **Deterministic lock-order tests:** a MySQL-only test helper records `FOR UPDATE`/`FOR SHARE` statements through
  `DB::listen` and asserts the table sequence for receive, PO cancel, SO cancel, invoice approval and transfer.
  SQLite drops lock clauses, so these tests run in the MySQL jobs.

### 2.3 Invariants
- I-1 `on_hand(w,v) = Σ signed movements(w,v)`; the chain `quantity_after(n) = quantity_before(n+1)` holds.
- I-2 `reserved(w,v) = Σ active reservations(w,v)` and `0 ≤ reserved ≤ on_hand`.
- I-3 PO line: `0 ≤ received + closed ≤ quantity`; requirement `received_quantity = Σ receipts`.
- I-4 Σ approved invoice quantity per PO line beyond received or ordered quantities is flagged and acknowledged, never silent.
- I-5 Payables:
  - obligation `remaining = amount − allocations ≥ 0`;
  - committed instruments ≤ remaining;
  - payment supplier = every allocated obligation's supplier;
  - payment method accepted by the account;
  - plan Σ obligations = `agreed_total`;
  - a cancelled obligation has remaining 0 for presentation.
- I-6 DECIMAL(19,4) with bcmath (`Decimal`, `InventoryQuantity`); display half-up to 2 dp; no floats.
- I-7 (PUR-06) Value = Σ movement value. The average changes only on valued inbound movements. Outbound movements are valued
  at posting and never recomputed. Unknown cost (`unit_cost` NULL) ≠ zero cost (0.0000 with an explicit source).
- I-8 (INV-02) `Opening(Y) + inbound − outbound ± adjustments ± count variances = Closing(Y)` and `Closing(Y−1) = Opening(Y)`,
  per (w,v), in quantity and value.
- I-9 Issued evidence is immutable: PO revisions, supplier quotations, GRNs, approved invoices including their control
  total, posted counts. Corrections are new records or compensating movements.

### 2.4 Tenancy, permissions, localisation, UI
- Composite tenant FKs; `TenantScopingTest`. Suppliers are organisation-level; purchasing, inventory and financial operations
  are store-scoped where the document belongs to a store, with explicit permissions (D-A2).
- Permissions live in `config/platform.php`, are provisioned per key by migration (`PermissionProvisioner`) and reach the UI
  through `tenant.permissions`.
- UI strings go in `resources/js/i18n/translations.ts`, FR + AR with type-enforced parity. Server messages are French (no
  `lang/ar`, L-6). Dates use the shared `formatDate`/`formatBusinessDate` (DD/MM/YYYY, P-36). Every page is checked for RTL,
  responsiveness and dark mode.
- Every state change calls `AuditLogger::record('entity.verb', …)` inside the transaction (`AuditCoverageTest`).
- Mutations surface refusals: every Inertia mutation renders its error bag or toasts it (P-19 pattern; reuse the invoice
  creation toast).

### 2.5 Migration and recovery strategy (all phases)
- **Additive only.** New tables and new nullable or defaulted columns. Relaxing a NOT NULL constraint (PUR-03) is documented
  as one-way once used. No drop or rename in the same release (`supplier_unit_cost` is deprecated).
- New tables get `sandbox_*` mirrors where the sandbox owns the workflow. Register every table in `OrganizationBackupSchema`,
  `OrganizationDataResetBundleRegistry`, the dependency graph and the selective reset categories; register new sequences in
  `OrganizationDataResetSequenceGuard`.
- **No historical rewrite, no automatic bulk repair.** Anomalies (stranded requirements, legacy payment/account mismatches,
  missing control totals, unpriced PO lines) get a read-only diagnostic report. Remediation is targeted, per record id,
  audited, and applied explicitly by the owner after a backup.
- Locally: check pending migrations and back up `commerce_erp` before migrating (LOCAL-01).
- Recovery: revert the merge, then roll back the phase's additive migrations while they hold no needed data; otherwise keep
  the columns and revert the code; organisation backup restore as last resort.

### 2.6 Testing strategy (agents prepare, owner executes)
- SQLite feature tests.
- MySQL critical job extended with Procurement and Inventory (A-03).
- PUR branches added to the complete-suite allowlist.
- Deterministic lock-order tests (§2.2e).
- Race scripts under `tests/Concurrency/`, wired into `mysql-concurrency`.
- Reconciliation reports.
- Frontend `tsc`, build and Vitest, including AR key checks and date formatting.

## 3. Dependencies
- PUR-02 → PUR-03 → {PUR-04, PUR-05} → PUR-06 → {PUR-07, INV-02}.
- PUR-08 after PUR-02, and after PUR-07 for credit notes.
- INV-01 after PUR-02 (P-14), with PUR-05 recommended (`occurred_at`).
- INV-02 after PUR-06 and INV-01.
- Parallel windows (disjoint files): PUR-08 with PUR-04/05; INV-01 with PUR-04/05.
- **Priority adopted:** PUR-03 immediately after PUR-02 (D-A3).

## 4. Phase specifications
PUR-02 is specified in full in the companion document; its summary is below. Every phase has the 17 required headings.

### PUR-02 — Existing workflow stabilisation and financial integrity
1. **Business**: existing purchasing, sales-conversion, payables and stock-visibility paths are priced, attributed, coherent,
   race-safe and give feedback.
2. **Coverage**: implemented with the defects listed.
3. **Findings**: see §1.9 (36 findings: 26 Tier 1, 10 Tier 2; spec §1).
4. **Architecture**: fixes in existing actions, plus:
   - `InventoryBalanceLocker::lockMany()`;
   - `UpdatePurchaseOrderLinePriceAction`;
   - `ClosePurchaseOrderLineRemainderAction`;
   - a supplier payment-method guard reusing the customer mapping;
   - the canonical lock order;
   - deterministic lock tests.
5. **Database**: purchase-order line price/close columns; `purchase_orders.closed_short_at`; organisation policy
   `inventory_low_stock_threshold`. All additive (spec §6).
6. **Rules**: spec §4.
7. **Frontend**: PO price column and edit; readiness card ordering and hidden-reason notes; close-remainder dialog;
   confirmation errors; quotation dialog remaining quantity; payment dialog method filtering and instrument routing; installment
   count, cancelled remaining and date formats; stock filters, threshold and labels; return form disposition hint.
8. **Permissions**: no new keys.
9. **Audit**: `purchase_order_line.price_updated`, `purchase_order_line.closed_short`, `procurement.requirement_restored`.
10. **Dependencies**: PR #107 merged; T00 re-validation.
11. **Tasks**: T00–T22 (spec §5).
12. **Regression**: RT-01..RT-38 (spec §8).
13. **Concurrency**: 5 race scripts plus deterministic lock tests (spec §9).
14. **UAT**: UAT-02-01..UAT-02-27 (spec §10).
15. **Reconciliation**: I-1..I-5; reports R-11..R-14 (spec §11).
16. **Migration/recovery**: spec §12.
17. **DoD**: spec §13.

### PUR-03 — Independent purchases and stock replenishment
1. **Business**: buy for stock, for a sales order or for a new product through one purchasing model. Flow: draft → approval
   (configurable) → ordered. Includes supplier currency, catalogue terms, reorder proposals, incoming quantities,
   organisation-level supplier-invoice activation, and store scoping per D-A2.
2. **Coverage**:
   - MF (P-02);
   - catalogue terms exist but are unused by POs (partly addressed by PUR-02 price proposal);
   - consolidated PO is backend only.
3. **Findings**: P-02, P-15, P-17 (currency), A-11; R-01..R-06, R-23.
4. **Architecture**:
   - PO lines get an optional demand link (`demand_type` sales_order | stock | new_product).
   - Sales lines keep today's path.
   - Stock lines are received by the same `ReceiveProcurementAction` without reservation.
   - `purchase_requests` carry non-sales demand: manual, reorder proposal, out-of-stock article.
   - A new product is a draft variant validated before receipt; no free-text item can be received.
   - Multi-supplier coverage of one sales line (A-11) follows D-B2.
5. **Database (additive)**:
   - nullable SO FKs on `purchase_order_lines` and `procurement_receipts`, plus `demand_type` and `purchase_request_id`;
   - PO header totals (`subtotal_ht`, `discount_total`, `freight_ht`, `tax_total`, `total_ttc`) and approval columns;
   - line `discount_rate`, `tax_rate`, `line_total_ht`, `supplier_sku`;
   - tables `purchase_requests`, `purchase_request_lines`, `inventory_replenishment_rules`;
   - organisation policies `purchase_approval_threshold` (nullable = no approval) and `supplier_invoices_enabled` (nullable =
     follow the global env flag).
6. **States**:
   - draft → pending_approval → ordered → partially_received → received | cancelled, plus the closed_short flag;
   - approver ≠ creator above the threshold;
   - currency = supplier currency (fallback: organisation currency).
7. **Frontend**: "Nouvelle commande fournisseur" with prefilled catalogue terms; approval inbox; Réapprovisionnement page;
   "À recevoir" column; new-product line dialog; supplier-invoice activation in settings.
8. **Permissions**: `procurement.orders.create`, `procurement.approve`, `procurement.replenishment.manage`; catalogue keys
   reused.
9. **Audit**: `purchase_order.created|submitted|approved|rejected|ordered`, `purchase_request.*`, `replenishment_rule.*`.
10. **Dependencies**: PUR-02; D-A2, D-A4, D-B2.
11. **Tasks**: schema; draft CRUD; approval; stock-receipt branch; replenishment planner (min/max vs available + incoming);
    new-product flow; store-scope alignment of list, detail and supplier obligations; org-level invoice flag with fallback;
    exports.
12. **Regression**: sales-driven flow unchanged; stock receipt is free stock; NULL links never reserve; threshold and
    segregation; currency mismatch refused; global flag still works when the policy is NULL.
13. **Concurrency**: double approval; stock receipt vs PO edit; replenishment proposal accepted twice.
14. **UAT**: stock PO → approve → receive → available; sales PO unchanged; restricted user and other store refused.
15. **Reconciliation**: I-3 on every line; incoming = Σ open remainders.
16. **Migration**: nullability change is one-way once stock lines exist. Existing rows get `demand_type = sales_order` by
    column default (no data rewrite).
17. **DoD**:
    - stock, sales and new-product purchases are receivable through one path;
    - tests prepared;
    - owner UAT passed;
    - store scoping matches D-A2.

### PUR-04 — Supplier consultations, purchasing documents and communication
1. **Business**: RFQ to several suppliers; immutable supplier quotations; comparison; conversion; PO revisions; PDF, e-mail
   and WhatsApp; attachments; archive.
2. **Coverage**: availability requests implemented (quantity and note only); the rest MF.
3. **Findings**: R-07..R-09, R-24.
4. **Architecture**:
   - `supplier_consultations` → lines → `supplier_quotations` (immutable once recorded: validity, currency, lead time) → lines.
   - Conversion stores `supplier_quotation_line_id` and `price_source = quotation` on PO lines.
   - `purchase_order_revisions` holds a frozen JSON snapshot plus the PDF hash per issued version.
   - Documents go through `DocumentPdfService`/`DocumentTemplateRegistry` (`documents.purchase_order.v1`,
     `documents.supplier_consultation.v1`).
   - E-mail goes through `document_email_deliveries` plus `DocumentEmailController::purchaseOrder`; WhatsApp through
     `WhatsAppContactLinkResolver` with a temporary signed link.
   - `procurement_attachments` is polymorphic and generalises `AttachSupplierInvoiceFileAction`.
   - A `supplier_communications` log records every sending.
5. **Database**: tables above; `purchase_order_lines.supplier_quotation_line_id`; `purchase_orders.current_revision`.
6. **States**:
   - consultation draft → sent → closed | cancelled;
   - quotation recorded → accepted | rejected | expired;
   - revision issued (immutable);
   - every sending logged.
7. **Frontend**: Achats › Consultations (comparison grid, convert); PO PDF/send/revisions; attachments panel; Archive.
8. **Permissions**: `procurement.consultations.manage`, `procurement.documents.send`, `procurement.attachments.manage`.
9. **Audit**: `supplier_consultation.*`, `supplier_quotation.recorded|accepted`, `purchase_order.revision_issued|sent`,
   `procurement_attachment.*`.
10. **Dependencies**: PUR-03.
11. **Tasks**: schema; actions; conversion; snapshotting; renderer, template and stamp; e-mail; signed link; attachment
    service; archive; FR/AR.
12. **Regression**: immutability; conversion copies price and currency; revision hash stable; attachment spoofing and
    cross-tenant access refused.
13. **Concurrency**: double conversion; revision issue during receipt.
14. **UAT**: RFQ to 3 suppliers → 2 answers → compare → convert → PDF → e-mail → revise → history.
15. **Reconciliation**: every PO line price has a source (catalogue, quotation, manual).
16. **Migration**: new tables only; existing POs have revision 0 ("non émis").
17. **DoD**: for any PO the owner can show what was asked, answered, sent and when.

### PUR-05 — Goods receipts, discrepancies, substitutions and stock traceability
1. **Business**: one delivery = one numbered receipt with accepted, quarantine and rejected quantities. Also covers
   unavailable lines, substitutions, excess prevention and reversal, plus visible quarantine, the condition ledger and the
   movement journal.
2. **Coverage**: per-line receipts implemented; P-28, P-29 (view) and P-34 open.
3. **Findings**: P-28, P-29, P-34; R-10..R-15.
4. **Architecture**:
   - `goods_receipts` (numbered; draft → posted | reversed) → `goods_receipt_lines` (ordered vs received variant, accepted,
     quarantine, rejected). Posting calls `ReceiveProcurementAction` per line in one transaction.
   - `purchase_substitutions` require approval and never overwrite the PO line.
   - Quarantine generalises `inventory_condition_movements` (nullable `procurement_receipt_line_id`).
   - Reversal uses movement type `supplier_receipt_reversal`; refused once invoiced or consumed.
   - Stock overview adds a "Quarantaine" column from `ReturnConditionStock::balances()`.
   - New condition-ledger page and export.
   - Movement journal shows before/after, reason, linked sources and filters; the export gains a source reference column.
5. **Database**: tables above; `procurement_receipts.goods_receipt_line_id`; nullable `inventory_movements.occurred_at` (NULL ⇒
   `created_at`); new movement type.
6. **States**:
   - substitution requested → approved | rejected;
   - over-receipt tolerance policy, default 0;
   - unavailable line closes its remainder (PUR-02 close-short).
7. **Frontend**: Réception page; GRN PDF; substitution dialog; reversal with confirmation; quarantine column; condition
   ledger; journal filters and links; product history across all variants.
8. **Permissions**: `procurement.receive` (reuse), `procurement.substitutions.approve`, `procurement.receipts.reverse`.
9. **Audit**: `goods_receipt.posted|reversed`, `purchase_substitution.*`.
10. **Dependencies**: PUR-03.
11. **Tasks**: schema; posting; quarantine generalisation; substitutions; reversal; traceability UI and exports; GRN
    document; invoice-to-GRN matching.
12. **Regression**: atomic multi-line GRN; substitution required for another variant; reversal guards; quarantine outside
    on_hand; write-off creates no movement (P-29).
13. **Concurrency**: two GRNs exceeding a remainder; reversal vs confirmation.
14. **UAT**: 3-line delivery (damaged, substituted, short) → GRN PDF → quarantine visible → invoice matches GRN.
15. **Reconciliation**: Σ accepted = Σ `supplier_receipt` movements; quarantine = Σ condition movements.
16. **Migration**: legacy receipts have no header ("Réception historique"); no backfill.
17. **DoD**: every receipt traceable delivery → lines → movements → invoice; quarantine and write-offs visible.

### PUR-06 — Purchase-cost capture, cost history and valuation
1. **Business**: actual cost at receipt, adjusted at invoice; price history; valuation under the approved method (D-C1). No
   invented costs; unknown cost is distinct from zero.
2. **Coverage**: editable `product_variants.purchase_price` only.
3. **Findings**: R-16.
4. **Architecture**:
   - `inventory_movements.unit_cost` and `value` (nullable 19,4), with `cost_source` = po_price | invoice_price |
     declared_opening | average | zero_declared | unvalued;
   - `inventory_cost_states` (average_cost, valued quantity, value, unvalued quantity);
   - `purchase_price_history`;
   - a single cost-engine writer (architecture test).
5. **Database**: as above; FX snapshot per D-C5.
6. **Rules**:
   - unknown-cost quantities tracked apart and excluded from totals, with a warning;
   - zero cost only with an explicit declared source.
7. **Frontend**: cost history on the product page; valuation report; "Stock non valorisé" worklist; visible only with
   `product_cost.view`.
8. **Permissions**: `product_cost.*`, `inventory.valuation.view`.
9. **Audit**: `inventory_cost.revalued|opening_declared`.
10. **Dependencies**: PUR-05; D-C1..D-C6.
11. **Tasks**: columns; engine; valuation of every movement type; invoice revaluation; opening declaration import; history;
    reports.
12. **Regression**: exact CMUP cases; outbound at average; unknown ≠ zero; transfers keep value.
13. **Concurrency**: simultaneous receipts updating one average (lock level 11).
14. **UAT**: receive at 100 then at 120 → average 110; sell; invoice at 125 → revalue per D-C2.
15. **Reconciliation**: Σ movement value = cost state; export = screen.
16. **Migration**: legacy movements stay unvalued. The opening declaration is an explicit, audited, reversible import at an
    approved cut-off.
17. **DoD**: valuation reconciles with movements; every valued figure has a source.

### PUR-07 — Supplier returns and credit notes
1. **Business**: return goods from stock or quarantine; return document; supplier credit note and allocation.
2. **Coverage**: MF.
3. **Findings**: R-17.
4. **Architecture**:
   - `supplier_returns` with lines;
   - movement type `supplier_return`, valued per D-C3; returns from quarantine consume condition balance;
   - `supplier_credit_notes` mirror supplier invoices and post a negative payable through obligations and allocations.
5. **Database**: tables, movement type, allocation type.
6. **States**:
   - return draft → shipped → credited | closed;
   - credit note draft → approved → allocated | void;
   - over-return refused.
7. **Frontend**: Retours fournisseurs; return PDF; credit-note form; allocation shown on the statement.
8. **Permissions**: `procurement.returns.manage`; `supplier_invoices.*` reused for credit notes.
9. **Audit**: `supplier_return.*`, `supplier_credit_note.*`.
10. **Dependencies**: PUR-05, PUR-06.
11. **Tasks**: schema; actions; movement; credit note; allocation; documents; exports.
12. **Regression**: over-return refused; stock and value reduced; payable reduced; void restores.
13. **Concurrency**: return vs confirmation on the last units; credit allocation vs payment.
14. **UAT**: receive 10, return 2 from quarantine, credit note, balance reduced.
15. **Reconciliation**: Σ returns ≤ Σ receipts per line; payables identity includes credit notes.
16. **Migration**: new tables only.
17. **DoD**: traceable GRN → return → movement → credit note → allocation.

### PUR-08 — Complete supplier financial management
1. **Business**: advances and their allocation; multi-invoice payments; aging; supplier statement; purchase journal and VAT;
   supplier-invoice and installment exports; supplier-invoice fiche PDF/print (P-38); supplier documents in the accountant
   dossier; duplicate-payable warnings.
2. **Coverage**: obligations, payments and instruments implemented; multi-invoice backend only; the rest MF.
3. **Findings**: P-17 (duplicates), P-38; R-18.
4. **Architecture**:
   - advance = outgoing payment with an unallocated remainder (mirrors the customer advance design);
   - `SupplierStatementService` and `SupplierAgingReport` modelled on the customer services;
   - Export Studio reports `purchase_journal`, `purchase_vat`, `supplier_ledger`, `supplier_invoices`,
     `supplier_installment_plans`;
   - template `documents.supplier_invoice.v1` (internal fiche of a received invoice, not a reissue);
   - accountant package parts for supplier invoices and their attachments.
5. **Database**: advance table or columns; no change to existing payment rows.
6. **Rules**: Σ allocations ≤ payment; advances only to the same supplier and currency; closed-period guard.
7. **Frontend**: supplier fiche tabs (statement, aging, advances); multi-invoice payment dialog; exports; supplier-invoice
   PDF/print/e-mail.
8. **Permissions**: `finance.outgoing_payments.manage`, `finance.export`, `supplier_invoices.view`.
9. **Audit**: `supplier_advance.*`, supplier-invoice document sent.
10. **Dependencies**: PUR-02 (P-10, P-11, P-24, P-25); PUR-07.
11. **Tasks**: advances; allocation UI; statement and aging; five reports; fiche; dossier parts.
12. **Regression**: advance exactness; statement opening and closing; aging as of a date.
13. **Concurrency**: one advance allocated to two invoices concurrently.
14. **UAT**: advance 5 000 → invoice 8 000 → allocate → cheque for the remainder via the instrument lifecycle → statement,
    aging, exports, dossier.
15. **Reconciliation**: payables identity R-8..R-10 plus advances; journal = Σ approved invoices.
16. **Migration**: additive; legacy workaround obligations listed, not converted.
17. **DoD**: the accountant extracts journal, VAT, ledger, statements, invoices and supporting documents for a period.

### INV-01 — Physical inventory count sessions and approved adjustments
1. **Business**: count by warehouse and category; frozen or cut-off mode; sheets; blind multi-user entry; recount; approval;
   posting; report.
2. **Coverage**: single-line adjustment only; MF.
3. **Findings**: R-19 (needs P-14 fixed).
4. **Architecture**:
   - `inventory_count_sessions` → `inventory_count_lines` → `inventory_count_entries`;
   - posting via `AdjustInventoryAction` per line under lock levels 9 and 12;
   - frozen mode blocks movements in scope (guard in the locker);
   - cut-off variance = counted − (snapshot + post-snapshot movements).
5. **Database**: tables; sequence.
6. **States**: draft → counting → review → approved → posted | cancelled; segregation per D-C7.
7. **Frontend**: Inventaire › Sessions; sheet PDF/XLSX; mobile entry; variance grid; report.
8. **Permissions**: `inventory.counts.view|manage|count|approve|post`.
9. **Audit**: `inventory_count.*`.
10. **Dependencies**: PUR-02; PUR-05 recommended.
11. **Tasks**: schema; lifecycle; snapshot; entry; recount; approval; posting; freeze guard; documents.
12. **Regression**: posting = variances; frozen scope refuses movements; cut-off arithmetic; cancellation leaves stock unchanged.
13. **Concurrency**: posting vs sale (cut-off); two counters on one line.
14. **UAT**: warehouse with 3 variances, recount one, approve, post, check movements and report.
15. **Reconciliation**: after posting, on_hand = counted (frozen) or counted + later movements (cut-off).
16. **Migration**: new tables only.
17. **DoD**: an annual count runs end to end and is audited.

### INV-02 — Historical inventory, annual reconciliation and valuation
1. **Business**: quantity and value at any date (P-35); year-end snapshot; annual reconciliation; year-over-year
   comparison; inventory period closure. The comparison covers new products, exhausted stock, receipts, returns, losses and
   adjustments.
2. **Coverage**: quantity derivable from `quantity_after`, not implemented; value MF.
3. **Findings**: P-35; A-04 (optional constraint); R-15, R-20, R-21.
4. **Architecture**:
   - `inventory_period_snapshots` (quantity, value, unvalued quantity, transit, quarantine);
   - `InventoryHistoryService::asOf()` by `occurred_at` (fallback `created_at`);
   - reconciliation report by movement category (I-8);
   - YoY categories: continuing, new, exhausted, discontinued;
   - `InventoryClosedPeriodGuard` modelled on `FinanceClosedPeriodGuard`, called by every movement writer;
   - optional `reserved ≤ on_hand` CHECK (D-C3).
5. **Database**: snapshot and closure tables; optional CHECK constraint through a migration that first fails safely if
   violations exist.
6. **Rules**: snapshots immutable after closure; backdated writes into a closed period refused; reopening audited.
7. **Frontend**: Inventaire › Historique (as-of); Clôture annuelle; Comparaison N/N-1; exports.
8. **Permissions**: `inventory.periods.close|reopen`, `inventory.valuation.view`.
9. **Audit**: `inventory_period.closed|reopened`, snapshot creation.
10. **Dependencies**: PUR-06, INV-01; D-C8.
11. **Tasks**: history service; snapshot job; closure guard; reports; exports; comparison layout aligned with the owner's
    workbook.
12. **Regression**: as-of = replay; I-8 per variant; closure refuses backdated writes.
13. **Concurrency**: closure vs posting on the boundary date.
14. **UAT**: close N-1; compare N vs N-1 by category for a sample.
15. **Reconciliation**: I-8 in quantity and value; snapshot totals = valuation report.
16. **Migration**: legacy years snapshot in quantity only; value only where valued.
17. **DoD**: annual reconciliation and comparison reproducible from movements and approved for the accountant.

## 5. Architectural defaults adopted (pending owner confirmation where marked ●)
| ID | Default | Applies to |
|---|---|---|
| D-A1 | PUR-02 starts from staging after PR #107 merge | PUR-02 |
| D-A2 (confirmed by the owner 2026-12-26) | Suppliers organisation-level. Purchasing, inventory and financial operations store-scoped with explicit permissions. List/detail reads filtered to the user's stores unless the role holds organisation-wide access | PUR-03 (P-15) |
| D-A3 | PUR-03 is prioritised after PUR-02 | roadmap |
| D-A4 | Approval thresholds configurable (organisation policy), never hardcoded | PUR-03 |
| D-A5 | Catalogue price is proposed only when active, same currency, quantity ≥ MOQ and a multiple of `order_multiple`; authorised override with audit | PUR-02 |
| D-A6 | No automatic bulk repair: read-only diagnostic, targeted per-id remediation, audited | all |
| D-A7 | Organisation-level supplier-invoice activation, NULL = follow global flag | PUR-03 |
| D-A8 ● | CMUP proposed valuation method | PUR-06 |
| D-A9 | Never infer historical costs from current catalogue prices. Explicitly approved opening costs at a controlled cut-off. Unknown ≠ zero | PUR-06 |

## 6. Valuation method and legacy-data strategy (for owner and accountant approval)
**D-C1 Method**
| Option | Pros | Cons |
|---|---|---|
| **CMUP perpetual** (proposed) | CGNC-accepted; one cost per variant; simple returns and transfers | Averages individual purchase prices |
| FIFO (PEPS) | CGNC-accepted; closer to replacement cost | Cost layers and layer consumption on every outbound |
| Standard / last cost | Simplest | Not historical; weak for annual accounts |

Sub-decision: average per organisation (proposed, transfers keep cost) or per warehouse.
- **D-C2** Invoice price differences: revalue remaining stock (proposed) or expense the variance.
- **D-C3** Supplier-return valuation: current average (proposed) or original receipt cost. The `reserved ≤ on_hand` DB
  constraint is decided after a production data scan; the scanner already reports violations.
- **D-C4** Legacy stock:
  - L1 Unvalued (default): legacy quantities flagged and excluded from value totals.
  - **L2 Declared opening valuation at a cut-off** (proposed, with L1 fallback): imported by the owner or accountant, audited
    and reversible.
  - L3 Derived from approved invoices where they match receipts (limited by P-01).
  - Current catalogue or `purchase_price` values are never used unless explicitly chosen as the L2 source.
- **D-C5** FX: rate snapshot per document, or organisation currency only.
- **D-C6** Landed costs: in or out of PUR-06.
- **D-C7** Count approval thresholds and segregation.
- **D-C8** Year-over-year layout (align with the owner's existing comparison workbook).
- **D-C9** Lots, serials and expiry: out of scope unless requested.

## 7. Business decisions (approved by the owner on 2026-12-25)
| ID | Approved direction | Applied in |
|---|---|---|
| D-B1 | Draft orders may generate **planning** requirements and supplier availability requests; planning is kept distinct from committed purchasing (PO) and inventory reservations (P-20) | PUR-02 (documented), PUR-03 |
| D-B2 | Partial supplier availability with explicit remaining quantities; requirements may be split across suppliers without exceeding the outstanding requirement (P-21, A-07, A-11) | PUR-02 (remaining, A-07), PUR-03 (multi-supplier split) |
| D-B3 | Keep the "Sur commande" POS workflow and clear shortage warnings; sourcing, confirmation and fulfilment rules enforced (P-23) | no change (current behaviour) |
| D-B4 | Supplier cheques/LCN go through the instrument lifecycle; direct payments cannot bypass tracking or account compatibility (P-24, P-25) | PUR-02 T19 |
| D-B5 | Conversion preserves the quotation customer identity, including a typed anonymous name (P-18) | PUR-02 T15 |
| D-B6 | DSP-000003..6 preserved; discrepancies diagnosed read-only (R-13), no rewrite | PUR-02 T19 |
| D-B7 | Read-only diagnostics for stuck requirements, APV-000001 and SO-000007; no bulk repair; record-specific remediation needs separate approval | PUR-02 T00/T03 |
| D-B8 | Instrument entry exposed in authorised finance workflows without weakening role permissions | PUR-02 T19 |
| D-A2, D-A8, D-C1..D-C9 | see §5 and §6 | PUR-03, PUR-06, INV-01/02 |

## 8. Outstanding validation (explicitly open)
| ID | Item | Class |
|---|---|---|
| V-1 | Content of six downloaded PDF/XLSX files | manual |
| V-2 | OpenSpout 5 workbook compatibility (Excel / LibreOffice) | manual |
| V-3 | Supplier-invoice attachments and product import execution | manual |
| V-4 | Restricted-role permissions and cross-tenant tests in the browser | manual + coverage |
| V-5 | Server-side overpayment, wrong-supplier and future-dated payment validation | code-confirmed (overpayment enforced; wrong supplier and future date missing → PUR-02); runtime pending |
| V-6 | Supplier instrument commitments, cancellation and settlement | manual (access depends on finance profile, P-25) |
| V-7 | MySQL race reproduction (P-04, P-07, P-09, A-01, A-05) | environment |
| V-8 | Infrastructure, backup, SMTP, queue, scheduler | environment |
| V-9 | Full Arabic and mobile acceptance | manual |
| V-10 | Deployed commit used during the browser audit | deployment |
| V-11 | Audit history of QA Caisse `accepted_methods` around DSP-000003..6 | QA data |
| V-12 | SO-000007 / QA-ACC-010 uncovered unit (UAT-FIX-03 FIX-04 pending diagnostic) | QA data |
| V-13 | DEV-2/2026 `customer_id` value (P-18) and APV-000001 state vs shortage (P-22) | QA data |
| V-14 | Re-validation of P-14/P-19/P-21/P-22/P-30/P-32 on staging after PR #107 merge | deployment |

## 9. Validation limitations
- L-1 Static reading only; no runtime, browser or MySQL execution in this planning phase.
- L-2 Browser findings are taken as supplied; their screenshots and data were not re-inspected.
- L-3 DC items (P-08, P-09, P-12, P-17, A-05..A-11) await T00 re-verification or MySQL.
- L-4 PR #107 open; owner acceptance not recorded.
- L-5 POS and Export Studio items (P-31, A-09, P-39) are mapped to backlogs outside this roadmap.
- L-6 No server-side Arabic translation files (`lang/ar`).
- L-7 Sandbox procurement parity only sampled.

Implementation approved 2026-12-25 — progress in `PUR-INV-PROGRESS.md`.
