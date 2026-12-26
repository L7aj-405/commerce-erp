# INV-02 — Historical inventory, annual reconciliation and period closure: implementation specification

Status: **written** (2026-12-26), from the owner's Block C authorisation (D-C8 approved: flexible, configurable structure;
the owner's workbook is not yet available and does not block). Source scope: `PUR-INV-00-MASTER-ROADMAP.md` §4 "INV-02"
(P-35, R-15, R-20, R-21, I-8). Baseline: INV-01 at `9f68bc3`.

## 0. Approved directions and derived rules
| ID | Direction | Implementation rule |
|---|---|---|
| D-C8a | Flexible, configurable YoY structure | One reconciliation row model with every column below; exports go through Export Studio so the owner chooses, orders and saves columns (XLSX and PDF). When the workbook arrives, a saved Export Studio configuration reproduces its layout without code change |
| D-C8b | Columns | SKU, reference, barcode, designation, brand, warehouse; opening qty; receipts, receipt reversals, sales deliveries, customer returns, supplier returns, transfers in / out, adjustments, count variances, opening entries, other; theoretical closing; counted closing (latest posted count in the period) and count sessions; quarantine held and written off; opening / closing average; opening / closing value; unvalued and untracked quantities; coverage; movement count; supporting documents (drill-down to the movement journal with source documents) |
| D-C8c | Classification | Primary: `new`, `exhausted`, `unchanged`, `adjusted`, `active` (precedence in that order); flags: `unvalued`, `counted` |
| D-C8d | Org-wide aggregation cancels internal transfers | Grouping `variant` sums all warehouses; `transfers_in + transfers_out` must be 0 (check `transfers_cancel_out`) |
| D-C8e | Quantity history ≠ valuation availability | Quantity is rebuilt from movements; value from valuation entries. Before a variant's first valuation entry the quantity is **untracked** (no history), distinct from **unvalued** (tracked, unknown cost). Neither is shown as zero |
| C2-1 | Effective date | `occurred_at`, else the creation day — the same rule the cost engine uses for entry `effective_date` (quantity and value reconcile) |
| C2-2 | Value per warehouse | The average is per organisation (D-C1): values are given on organisation (`variant`) rows only; warehouse rows carry quantities and the organisation average, never an allocated value |
| C2-3 | Never infer historical cost | No current price, catalogue or `purchase_price` is read by any INV-02 service |
| C2-4 | Closure | `closed_through` per organisation. Closing day must be in the past; no open count session dated in the period. Every movement and valuation entry dated ≤ `closed_through` is refused (model `creating` hooks, shared lock on the period row). Reopening: only the last closing, mandatory reason, audited; snapshot rows of a reopened closing are kept as history |
| C2-5 | Snapshots | At closing: per (warehouse, variant) quantity and quarantine held; per variant valued / unvalued / untracked quantity, value, average, `valuation_available`. Immutable |
| C2-6 | Quarantine history | From the condition ledger by creation day (outside on_hand; information); in-transit history is not reconstructed (only current) |
| C2-7 | Historical reserved quantities | Not reconstructable (reservations are not a ledger); never shown for past dates |

## 1. Components
- `InventoryHistoryService`: `quantitiesAsOf`, `movementsBetween` (categories), `valuationAsOf`, `valueMovementsBetween`,
  `quarantineAsOf`, `conditionMovementsBetween`, `firstMovementDays`.
- `InventoryPeriodReconciliation`: `build(from, to, group, filters)` (I-8 per row, `identity_gap`, classification,
  checks) and `compareYears(year)` (N vs N−1, `continuity` Closing(N−1) = Opening(N)).
- `InventoryClosedPeriodGuard` + hooks on `InventoryMovement` and `InventoryValuationEntry`.
- `ManageInventoryPeriodAction::close|reopen`; tables `inventory_period_locks`, `inventory_period_closures`,
  `inventory_period_snapshots`.
- Pages: Inventaire › Historique (as-of), Rapprochement de période, Comparaison N / N−1, Clôtures; Export Studio reports
  `inventory_as_of`, `inventory_period_reconciliation`, `inventory_annual_comparison`, `inventory_period_snapshot`,
  `inventory_count_variances`; accountant dossier part `inventory_closing`.

## 2. Lock order
- Writers: balances (9) → movement insert reads the period row **shared** → cost states (11) …; valuation entries read it
  shared too. Shared locks never conflict with each other.
- Closing / reopening: the period row **exclusive** as the first statement, then only reads and inserts of snapshot rows; it
  takes no other lock, so it cannot deadlock with writers.

## 3. Permissions and audit
- `inventory.periods.view`, `inventory.periods.close`, `inventory.periods.reopen`; values additionally need
  `inventory.valuation.view`.
- Audit: `inventory_period.closed` (totals, rows), `inventory_period.reopened` (reason).

## 4. Invariants
- INV-H1 `quantitiesAsOf(today)` = current `on_hand` for every balance whose history is complete (ledger gap otherwise
  reported).
- INV-H2 Opening + Σ categories = closing for every row (identity_gap = 0).
- INV-H3 Closing(N−1) = Opening(N).
- INV-H4 Org-wide transfers cancel out.
- INV-H5 After closing D, no movement or valuation entry dated ≤ D can be created; snapshot = recomputed as-of D.
- INV-H6 Unknown values stay NULL; untracked ≠ unvalued.

## 5. Tasks
1. T01 schema, guard, history service, reconciliation, closure actions.
2. T02 controllers, pages, Export Studio reports, accountant dossier part, FR + AR.
3. T03 tests (as-of = replay, I-8, transfers, closure guard, reopen, permissions) and the closure-vs-posting race.

## 6. Implementation notes (filled as tasks land)
- T01 (`ec8658d`, lead): schema, guard hooks, history service, reconciliation, closure actions.
- T03 review fixes (`264e085`): goods held only in quarantine or written off get a reconciliation row; stock held only at
  unknown cost (unvalued or untracked) has a NULL value in history, reconciliation and snapshots, never 0.
- Registries (`6db1d0d`): the period and count tables are in organisation backups, both data-reset scopes, the reset
  dependency graph and the Test Mode guard.
- Manual adjustments are always dated today, so only dated receipts (and count postings) can hit a closed period through the
  UI; the guard still covers every writer.
