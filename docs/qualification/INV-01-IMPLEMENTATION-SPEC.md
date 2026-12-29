# INV-01 — Physical inventory count sessions: implementation specification

Status: **written** (2026-12-26), from the owner's Block C authorisation (D-C7 approved, D-C9 confirmed out of scope).
Source scope: `PUR-INV-00-MASTER-ROADMAP.md` §4 "INV-01" (R-19). Branch `feat/procurement-inventory-lifecycle`, baseline
`9d9f469` (Block B handover). Sub-rules that the approved directions leave open are listed in §0 as C1-* defaults: they are
applied and documented, and none of them changes an approved direction.

## 0. Approved directions and derived rules
| ID | Direction | Implementation rule |
|---|---|---|
| D-C7a | No user approves their own variance | A line's approver must not have recorded any entry of the line's **final counting round** (voided entries included). A second-level approver must also differ from the first-level approver |
| D-C7b | Every non-zero variance needs an independent authorised approval | `inventory.counts.approve` + D-C7a. Zero-variance lines need no approval and are never posted |
| D-C7c | Configurable quantity and monetary thresholds for additional approval | Organisation policy columns `inventory_count_quantity_threshold` and `inventory_count_value_threshold` (nullable = rule off). A line needs **two** approvals when `|variance qty| ≥ quantity threshold` or `|variance value| ≥ value threshold` |
| D-C7d | Unknown valuation never silently zero | Variance value = `variance qty × average cost` at submission; **null** (shown "Inconnu") when the variant has no known average. When a value threshold is configured, an unknown value **counts as reaching it** (two approvals) |
| D-C7e | Closed sessions immutable | Lines, entries, approvals and sessions cannot change once `posted`, `closed` or `cancelled` (model guards + action checks) |
| D-C7f | Later corrections are separate, documented and authorised | Only through the standard stock adjustment (`inventory.adjust`, mandatory reason). The closed session links to it in the UI, never edits itself |
| D-C9 | Lots, serials, expiry out of scope | Counts are per (warehouse, variant) only |
| C1-1 | One warehouse per session | Multi-warehouse campaigns are several sessions; the report can group them by count date |
| C1-2 | Two modes | **cut-off** (default; operations continue) and **frozen** (every write on a balance in scope is refused until posting or cancellation) |
| C1-3 | Expected physical quantity | `expected = on_hand − in_transit_out`, where `in_transit_out` = Σ lines of transfer requests in status `shipped` whose source is the warehouse (goods on the truck are still in source on_hand but not on the shelf). Reserved stock is physically present and is counted. Quarantine is outside on_hand (PUR-05) and is shown for information only, never posted |
| C1-4 | Cut-off arithmetic without movement replay | Each count entry records, under the balance lock, `on_hand_at_entry` and `in_transit_at_entry`. A line's expected quantity is the value captured by the **last non-voided entry of the final round**; `variance = counted − expected`. This equals `snapshot + movements after snapshot up to the count`, race-free. Limitation: a multi-zone line counted over a long period takes the expected value at its last entry (frozen mode recommended for such lines) |
| C1-5 | Multi-user counting | Entries are append-only and summed per round (zone counting). A counter voids their own entry (void row, never delete). Two counters may count the same line concurrently: entries serialise on the line lock |
| C1-6 | Blind count | Session flag `blind` (default true): users holding only `inventory.counts.count` never receive expected, snapshot or variance figures (server-side omission, not CSS) |
| C1-7 | Recount | A reviewer sends lines back (`recount_requested`); the line's round increments; previous rounds stay for audit; only the final round counts |
| C1-8 | Posting | One transaction for the whole session: all balances in variance (canonical order), cost states (ascending), then the session row. Each non-zero line becomes one `adjustment_in` / `adjustment_out` movement through `AdjustInventoryAction::record()` (same reserved-stock rule, same cost engine: valued at the average, unknown average → unvalued), `reference_type = inventory_count_line`, `occurred_at = count_date`. A line whose negative variance would leave `on_hand < reserved` blocks the whole posting with a list of lines (release or reallocate the reservation first) |
| C1-9 | Inactive variants | Count posting accepts an archived variant (correcting physical reality); the warehouse must be active |
| C1-10 | Closing and archiving | `close` (after posting) renders the final count report PDF, stores it on the documents disk with its SHA-256, and makes the session read-only |
| C1-11 | Live only | Sessions, sheets and pages 404 in Test Mode (as valuation, P6-5) |

## 1. Current state (verified at 9d9f469)
- Only single-line adjustments (`AdjustInventoryAction`, `ManualStockAdjustmentAction`); no session, no snapshot, no
  approval, no freeze. Balances are locked only through `InventoryBalanceLocker` (level 9).
- Movements are immutable; `occurred_at` (PUR-05) carries the effective date; the cost engine values each movement.

## 2. Target model
### 2.1 Tables (additive, live only)
- `inventory_count_sessions`: number `INV-YYYY-####` (sequence table), warehouse, mode (`cut_off|frozen`), blind, status
  (`draft|counting|review|approved|posted|closed|cancelled`), `count_date`, scope filters (JSON: category ids, brand ids,
  product ids, include zero stock), notes, actor/time columns per transition, `row_version`, archived document path + sha256.
- `inventory_count_lines`: session, variant, round, snapshot (`on_hand`, `reserved`, `in_transit_out`, `quarantine`,
  `average_cost` nullable, `value` nullable), expected / counted / variance quantity, variance value (nullable),
  `approvals_required` (0/1/2), status (`pending|counted|recount_requested|approved|posted`), `posted_movement_id`.
- `inventory_count_entries`: line, round, quantity, `on_hand_at_entry`, `in_transit_at_entry`, counted_by, counted_at,
  `voids_entry_id` (unique), note. Append-only.
- `inventory_count_approvals`: line, level (1|2), approved_by, approved_at, note. Unique (line, level).
- `inventory_balances.count_freeze_session_id` (nullable, live table only): the freeze marker, read under the balance lock.
- `organizations.inventory_count_quantity_threshold`, `organizations.inventory_count_value_threshold` (nullable decimals).

### 2.2 Freeze guard
`InventoryBalanceLocker::lock()` refuses a balance whose `count_freeze_session_id` is set, unless the running code is that
session's own operation (`InventoryCountFreeze::within($sessionId, fn)`). Because the marker is read from the row the
locker has just locked `FOR UPDATE`, the check is a current read: a writer either committed before the freeze (and is in
the snapshot) or sees the marker. Every writer goes through the locker, so movements, reservations, transit holds and
transfers are all covered.

### 2.3 Lifecycle and lock order
| Step | Locks (canonical order) |
|---|---|
| create / edit scope (draft) | session (12) |
| start counting (snapshot, freeze) | balances of the scope via `lockMany` (9), session (12) |
| record / void entry | balance of the line (9), session (12), line |
| submit for review (computes variances, approvals required) | session (12), lines |
| request recount, approve lines | session (12), lines |
| post | balances of non-zero lines (9), cost states (11), session (12), lines, sequences none |
| cancel (unfreeze) | balances of the scope (9), session (12) |
| close (archive) | session (12) |

### 2.4 Documents and pages
- Counting sheet PDF / XLSX (blind or not), variance report, final report (archived at closing).
- Pages: Inventaire › Inventaires physiques (list, create, show with tabs Lignes / Saisie / Écarts / Historique), a mobile
  friendly entry form (search by SKU / reference / barcode).

## 3. Permissions and audit
- `inventory.counts.view`, `inventory.counts.manage` (create, scope, start, submit, recount, cancel, close),
  `inventory.counts.count` (record and void own entries), `inventory.counts.approve`, `inventory.counts.post`. Owner and
  Admin system roles get all five.
- Audit: `inventory_count.created|updated|started|entry_recorded|entry_voided|submitted|recount_requested|line_approved|approved|posted|closed|cancelled`.

## 4. Tasks (each a separate commit)
1. T01 schema, models, permissions, policy columns, freeze guard, `AdjustInventoryAction::record()`.
2. T02 lifecycle actions (create, scope, start, entries, submit, recount, approve, post, cancel, close) and approval policy.
3. T03 controllers, routes, pages, sheets and reports, navigation, FR + AR.
4. T04 regression, authorisation and concurrency tests; MySQL race scripts.

## 5. Invariants
- INV-C1 Posting creates exactly one movement per non-zero line and none for zero lines; Σ movement quantities = Σ variances.
- INV-C2 After posting: `on_hand = counted + in_transit_out_at_entry + movements after the last entry` (cut-off) and
  `on_hand = counted + in_transit_out` (frozen).
- INV-C3 Cancellation never changes stock and removes every freeze marker of the session.
- INV-C4 A session posts at most once (session lock + status + `posted_movement_id`).
- INV-C5 No approval by a counter of the final round; level 2 ≠ level 1.
- INV-C6 Unknown value is null, never 0, and escalates when a value threshold exists.

## 6. Tests (prepared; the owner executes)
See `PUR-INV-TEST-REGISTER.md` §INV-01.

## 7. Implementation notes (filled as tasks land)
- T01/T02 (`9f68bc3`, lead): schema, freeze guard in `InventoryBalanceLocker::lock()` (`InventoryCountFreeze`, scoped
  binding), `AdjustInventoryAction::record()` shared with manual adjustments, actions `SaveInventoryCountDraft`,
  `StartInventoryCount`, `RecordInventoryCountEntry` (record / void / found variant), `SubmitInventoryCount`,
  `ReviewInventoryCount` (recount / approve), `PostInventoryCount`, `CancelInventoryCount`; `InventoryCountApprovalPolicy`.
- Start sets `count_date` to the snapshot day (the draft date is the planned date, kept in the audit). Posting dates the
  movements on it, so INV-02 as-of queries place variances on the count day.
- Frozen mode guards the balance lock itself: reservations, transit holds, POS sales and receipts on frozen balances are
  refused. Scheduled POS draft cleanup catches the refusal per draft and retries the next night.
- T04 review fixes (`c3b7089`): a session sent back for a partial recount keeps its already-approved lines on resubmission;
  entries are re-summed with a locking read (REPEATABLE READ snapshot can predate the line-lock wait).
- Residual window (documented, not fixed): `in_transit_at_entry` is a plain read; a transfer shipped from the warehouse in
  the same instant as an entry may be missed by that entry (a locking read would deadlock with shipping, which locks the
  request before the balance). The value is shown on the line; a recount resolves it; frozen mode blocks shipping.
- Expected quantity of a multi-zone line is the capture of its last entry (C1-4): use frozen mode for long multi-zone counts.
