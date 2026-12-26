# PUR & INV — Final consolidated handover (nine roadmap phases, Blocks A–C)

Branch `feat/procurement-inventory-lifecycle` (local only, no upstream, nothing pushed). Block A checkpoint `08e1876`,
Block B handover `9d9f469`, Block C head: see §D. Detail per block: `PUR-INV-BLOCK-A-CHECKPOINT.md`,
`PUR-INV-BLOCK-B-HANDOVER.md`, specifications `PUR-02..08-IMPLEMENTATION-SPEC.md`, `INV-01-IMPLEMENTATION-SPEC.md`,
`INV-02-IMPLEMENTATION-SPEC.md`. Nothing in this document has been executed by an agent: every test, race, build and
browser check below is for the owner.

## A. Implementation summary

### A.1 The nine phases
| Phase | Block | Delivered | Decisions applied |
|---|---|---|---|
| PUR-02 | A | sales-driven procurement integrity, canonical lock order, supplier invoice ↔ PO matching, close-short | D-A1, D-A5, D-A6 |
| PUR-03 | A | independent / stock / new-product POs, approval threshold, replenishment rules, purchase requests, store scoping, incoming quantities | D-A2, D-A3, D-A4, D-A7 |
| PUR-04 | A | supplier consultations, immutable quotations, award per article, PO PDF and revisions, e-mail / WhatsApp, communications log, attachments | Q-04-1..6 (defaults) |
| PUR-05 | A | numbered goods receipts (accepted / quarantine / rejected), quarantine decisions, substitutions, reversal, GRN PDF, condition ledger, `occurred_at` | Q-05-1..6 |
| PUR-06 | B | perpetual average per organisation, immutable valuation ledger, unvalued ≠ zero, invoice price differences, opening valuations, exchange-rate snapshots | D-C1, D-C2, D-C4, D-C5, D-C6, D-A8, D-A9 |
| PUR-07 | B | supplier returns, credit notes, credit allocations netted from payables | D-C3 |
| PUR-08 | B | supplier advances, statements, aging as of a date, six purchase exports, supplier fiche, accountant-dossier supplier parts | — |
| INV-01 | C | physical inventory count lifecycle with frozen / cut-off modes, blind multi-user counting, recount, D-C7 approvals, posting through the guarded adjustment path, archive | D-C7, D-C9 |
| INV-02 | C | inventory and valuation as of any date, period reconciliation (I-8), year-over-year comparison, period closure with immutable snapshots, inventory exports and dossier part | D-C8 |

### A.2 Block C in detail
**Block B decision closure**
- Credit-note creation, draft editing and approval follow the supplier-invoice activation policy; reading, PDF, void,
  allocation, reversal and sending of existing credit notes stay available (`8937966`).
- New: supplier credit-note fiche PDF; e-mail of the supplier-invoice fiche (behind the invoice kill switch) and of the
  credit-note fiche (always), through the purchasing document e-mail flow (`28e690b`).

**INV-01 — physical inventory** (`9f68bc3`, `c3b7089`, `d681ca8`)
- One warehouse per session `INV-YYYY-####`; scope by category, brand, product, with or without zero stock.
- Start freezes the snapshot under the balance locks: on hand, reserved, goods in transit out (shipped transfer requests),
  quarantine (information), average cost.
- Frozen mode: the balance locker refuses every write on a frozen balance except the session's own (sales, receipts,
  reservations, transfers, adjustments). Cut-off mode: operations continue; each entry captures on hand and in transit
  under the balance lock, so the expected quantity never races with movements.
- Entries are append-only, summed per round, voidable only by their author; found articles can be added.
- Submit: variance = counted − expected; value = variance × average, **NULL when unknown**; approvals required from D-C7.
- D-C7: every non-zero variance needs an approver who did not count the line's final round; a second, different approver
  above the quantity or value threshold, or when the value is unknown and a value threshold exists.
- Posting: one transaction, one `adjustment_in/out` per non-zero line through `AdjustInventoryAction::record()` (reserved
  stock protected, average valuation, unknown → unvalued), dated on the count day, `reference_type =
  inventory_count_line`; a line that would remove reserved stock blocks the whole posting; posting twice is impossible.
- Close archives the final report PDF with its SHA-256; posted / closed / cancelled sessions are immutable; later
  corrections go through the standard stock adjustment.
- Pages, counting sheets (PDF, XLSX, blind), variance report, D-C7 thresholds in the organisation policies.

**INV-02 — history and closure** (`ec8658d`, `264e085`, `7c4ac49`)
- `InventoryHistoryService`: quantity as of a date from movements; value from valuation entries; quarantine from the
  condition ledger. **Untracked** (no valuation history) and **unvalued** (cost unknown) are separate; neither is zero; no
  current price is ever used.
- `InventoryPeriodReconciliation`: per row the opening, receipts, receipt reversals, sales, customer and supplier returns,
  transfers in and out, adjustments, count variances, theoretical and counted closing, quarantine and write-offs, opening
  and closing average and value, coverage; classes new / exhausted / unchanged / adjusted / active and flag unvalued;
  organisation-wide grouping cancels internal transfers; N vs N−1 with the continuity check.
- Period closure: closing a past day snapshots quantities and valuation; afterwards every movement and valuation entry
  dated in the closed period is refused (shared lock on the period row); reopening the last closing needs a reason and is
  audited; snapshots are kept.

### A.3 Root causes corrected during Block C review
| Commit | Correction |
|---|---|
| `c3b7089` | resubmitting a session after a partial recount was refused (already-approved lines counted as uncounted) |
| `c3b7089` | two counters on one line could lose an entry: the re-sum used a plain read whose REPEATABLE READ snapshot predates the lock wait |
| `264e085` | goods held only in quarantine had no reconciliation row; wholly unvalued stock showed value 0 |
| `7c4ac49` | a warehouse filter set one warehouse's quantity against the organisation valuation; "new" ignored the effective day |
| `6db1d0d` | the 8 new tables were missing from organisation backups, both data-reset scopes, the reset dependency graph and the Test Mode guard |
| review | a shared lock on transfer requests in the entry capture would deadlock with shipping: rejected, residual window documented |

### A.4 Delegation (models actually used)
Opus (lead): Block C specifications, schema, freeze guard, `AdjustInventoryAction::record()`, all count lifecycle actions and
approval policy, history service, reconciliation, closure guard and actions, registries, every review and fix. Sonnet
subagents: credit-note PDF and supplier e-mail + tests; INV-01 pages, documents, close action, settings; INV-01 tests and
races; INV-02 pages, exports, dossier part; INV-02 tests and race. Every report was reviewed before commit.

### A.5 Limits and outstanding risks
See §F.

## B. Automated test checklist
`PUR-INV-TEST-REGISTER.md`, section "Consolidated sequential run": batches 0–12 (migrations → formatting → architecture
and tenancy → Block A → inventory → finance → Test Mode / settings / documents → whole SQLite suite → frontend → MySQL →
races → reconciliation → browser), each with command and expected result, then the per-phase tables.

## C. Manual browser UAT (owner) — `composer run dev`, http://localhost:8000, existing users of `commerce_erp`
Blocks A and B scenarios: `PUR-INV-BLOCK-A-CHECKPOINT.md` and `PUR-INV-BLOCK-B-HANDOVER.md` §C (B-01..B-16). End-to-end
chain first (E-01), then the Block C scenarios. Use two users with different roles (U1 counter, U2 approver, U3 owner).

| ID | Path | Steps | Expected | Fails if |
|---|---|---|---|---|
| E-01 | Achats → Réception → Facture → Paiement → Inventaire → Clôture | PO 10 × 100 → receive → invoice 10 × 110 → approve → pay half, advance the rest → sell 4 → count the warehouse (variance −1) → approve (U2) → post → close yesterday | each step's figures flow: valuation, payables, statement, count variance at the average, history as of yesterday = snapshot | any figure breaks continuity |
| C-01 | Paramètres › Politiques | set count thresholds 5 units / 500 | saved, audited | accepted negative |
| C-02 | Inventaire › Inventaires physiques › Nouveau | warehouse W1, cut-off, blind, scope one brand | draft INV-YYYY-0001 | number gap |
| C-03 | Démarrer | start C-02 | lines = articles of the brand in W1; frozen snapshot visible to U3, hidden to U1 | U1 sees expected quantities |
| C-04 | Saisie (U1, mobile width) | count 3 lines, one with two entries, void one entry | counted = sum, voided excluded | void of another user allowed |
| C-05 | Soumettre | with one line uncounted, then all counted | refused, then review with variances; unknown value shows "Inconnu" | 0 shown for unknown |
| C-06 | Écarts (U1) | try approving own line | refused "own count" | approved |
| C-07 | Écarts (U2) | approve; a 6-unit variance needs a second approver | level 1 recorded, session stays in review until U3 approves | single approval suffices |
| C-08 | Recomptage | send one line back, recount, resubmit | other approved lines kept; the line needs new approvals | resubmission refused |
| C-09 | Comptabiliser | post | one movement per non-zero line in the journal (reference INV-…), stock updated, valuation entries at the average | duplicate movements |
| C-10 | Double clic / two tabs | post again | "déjà comptabilisé" | second posting |
| C-11 | Clôturer | close the session, download the report | PDF archived; session read-only; "Corriger par un ajustement" link | edit possible |
| C-12 | Frozen mode | new frozen session on W2, start, then try a POS sale and a receipt of a frozen article in W2 | both refused with the session number; other warehouses work | sale accepted |
| C-13 | Frozen cancel | cancel C-12 | sale works again, stock unchanged | stock changed |
| C-14 | Reserved stock | count below a reserved quantity, approve, post | posting refused listing the line | reserved stock removed |
| C-15 | In transit | ship a transfer from W1, start a count of W1 | expected excludes the shipped quantity | variance equals the shipment |
| C-16 | Inventaire › Historique | as of today and as of a past date | today = stock page; past date = replay; values only with valuation rights; unvalued / untracked labelled | value 0 for unknown |
| C-17 | Rapprochement | current year, both groupings | identity check green; org-wide transfers cancel; classes shown | identity gap |
| C-18 | Comparaison N / N−1 | last year vs the year before | continuity check green; new / exhausted counts plausible | continuity break |
| C-19 | Clôtures | close yesterday, then receive a PO with a reception date before yesterday | closing listed with totals = history; backdated receipt refused; today's receipt accepted | backdated receipt accepted |
| C-20 | Réouverture | reopen with a reason, retry the receipt, close again | receipt accepted after reopening; audit rows; a new closing snapshot | reopen without reason |
| C-21 | Export Studio | the 5 inventory reports, XLSX and PDF, change columns and save a configuration | files open, totals = pages | 500 / mismatched totals |
| C-22 | Dossier comptable | month containing the closing | `inventory_closing` part in the ZIP; empty month → `_VIDE.txt` | ZIP broken |
| C-23 | Avoirs, feature off | disable supplier invoices for the organisation | new credit note refused; existing note opens, PDF, void and allocation work | historical note hidden |
| C-24 | Envoi | send an approved supplier-invoice fiche and a credit-note fiche | one mail each, communication logged; drafts refused | draft sent |
| C-25 | Arabic (RTL) | repeat C-04, C-16, C-17 in Arabic | translated, mirrored | raw keys |
| C-26 | Test Mode | open counts, history, closures | 404 / hidden | live data reachable |

Downstream checks after C-09 and C-19: movement journal, valuation journal, product stock card, `PUR-INV-RECONCILIATION-PROCEDURES.md`
R-D and R-E.

## D. Local status
- Repository `C:\Users\toshiba\Project dev\Work Laravel\claude\commerce-erp`, branch `feat/procurement-inventory-lifecycle`,
  no upstream, nothing pushed; no extra worktree.
- Block C commits after `9d9f469`: `8937966`, `28e690b`, `9f68bc3`, `c3b7089`, `ec8658d`, `d681ca8`, `6db1d0d`, `264e085`,
  `1aee32b`, `7c4ac49`, then this document's commit (final SHA: `git log -1`).
- Untracked on purpose (not part of this work): `docs/phase-1-foundation/*`, `docs/product-audit/`, `docs/sprint-1/`,
  `docs/finance/fc-03.2/staging-uat/`, `phpunit.mysql.local.xml`.
- Needed before UAT: database backup, `php artisan migrate` (19 migrations), `npm run build` (or `composer run dev`),
  navigation manifest regeneration.
- Start: `composer run dev` → http://localhost:8000.
- Checks run by agents: `php -l` and Pint on edited PHP files only. No test, race, TypeScript, build or browser check.

## E. Migration inventory and recovery strategy
| Migration | Phase | Kind | Rollback |
|---|---|---|---|
| `2026_12_26_000001_add_price_and_close_tracking_to_purchase_orders` | PUR-02 | columns | drops columns |
| `2026_12_26_000002_add_inventory_low_stock_threshold_to_organizations` | PUR-02 | column | drops column |
| `2026_12_27_000001_add_demand_types_totals_and_approval_to_purchase_orders` | PUR-03 | columns | drops columns |
| `2026_12_27_000002_create_purchase_requests_and_replenishment_rules` | PUR-03 | tables | drops tables |
| `2026_12_27_000003_provision_pur03_procurement_permissions` | PUR-03 | permissions | keeps permissions (no silent access change) |
| `2026_12_27_000004_provision_procurement_all_stores_permission` | PUR-03 | permission | keeps |
| `2026_12_28_000001_create_supplier_consultations_documents_and_attachments` | PUR-04 | tables (+ sandbox) | drops |
| `2026_12_28_000002_provision_pur04_procurement_permissions` | PUR-04 | permissions | keeps |
| `2026_12_29_000001_create_goods_receipts_and_substitutions` | PUR-05 | tables, `occurred_at` | drops |
| `2026_12_29_000002_provision_pur05_receipt_permissions` | PUR-05 | permissions | keeps |
| `2026_12_30_000001_create_inventory_valuation_tables` | PUR-06 | tables, rate columns | refuses when valuation data exist |
| `2026_12_30_000002_provision_inventory_valuation_permissions` | PUR-06 | permissions | keeps |
| `2026_12_31_000001_create_supplier_returns_and_credit_notes` | PUR-07 | tables | refuses when data exist |
| `2026_12_31_000002_provision_supplier_return_permissions` | PUR-07 | permissions | keeps |
| `2027_01_02_000001_add_supplier_advances` | PUR-08 | columns | drops columns |
| `2027_01_03_000001_create_inventory_count_tables` | INV-01 | 5 tables, freeze column, thresholds | refuses when count sessions exist |
| `2027_01_03_000002_provision_inventory_count_permissions` | INV-01 | permissions | keeps |
| `2027_01_04_000001_create_inventory_period_tables` | INV-02 | 3 tables, lock rows | refuses when closings exist |
| `2027_01_04_000002_provision_inventory_period_permissions` | INV-02 | permissions | keeps |

All migrations are additive: no column is dropped or rewritten, no historical record is changed.

Recovery strategy:
1. Before migrating: full `mysqldump` of `commerce_erp` (structure + data) and an organisation backup from Paramètres ›
   Sauvegardes; note `php artisan migrate:status`.
2. Migrate with `php artisan migrate --pretend` first, then `php artisan migrate`; never `migrate:fresh` on this database.
3. If a migration fails midway: MySQL DDL is not transactional — fix the cause and re-run (each migration checks
   existence where it alters shared tables), or restore the dump.
4. Rollback of Block C only: `php artisan migrate:rollback --step=4` while no count session or closing exists; otherwise the
   down() methods refuse on purpose and the dump is the recovery path.
5. Code rollback without schema rollback is safe: the new tables and columns are unused by older code (the freeze column
   is nullable, the lock rows are ignored).

## F. Final limits and outstanding risks
- Nothing has been executed: tests, races, TypeScript, build and browser UAT are pending (owner).
- Navigation manifest must be regenerated (`$env:UPDATE_NAV_MANIFEST=1; npm run test:frontend`) and its diff committed.
- INV-01: the expected quantity of a multi-zone line is the capture of its last entry (use frozen mode for long multi-zone
  counts); an entry captured at the exact moment a transfer ships from the warehouse may miss that shipment (visible on the
  line, recount resolves it); frozen mode blocks every write on frozen balances, including POS sales and reservation
  releases (nightly POS draft cleanup retries); count PDFs stop at 2 000 lines (archived report truncates with a note);
  unit costs and values need `product_cost.view`.
- INV-02: quantity history is exact only where the movement ledger matches balances (R-A.2 lists legacy gaps);
  historical in-transit and reserved quantities are not reconstructed; values are organisation figures (no per-warehouse
  value); the first closing of an organisation created after the migration relies on the MySQL gap lock (as the finance
  period guard); every movement now reads the period row with a shared lock (one indexed read).
- Optional `reserved ≤ on_hand` DB constraint (A-04 / D-C3) not added: needs the owner's production data scan first.
- D-C8: the owner's comparison workbook is still to be matched with a saved Export Studio configuration.
- Block A/B limitations listed in their handovers remain (except the credit-note gating, PDF and sending, now done).
- INV-02 pages, the five inventory exports and the dossier part have no dedicated automated tests yet (the keys are
  excluded from the generic Export Studio provider); covered by UAT C-16..C-22 — writing them is the first follow-up.
- Unknown values in exports: empty cell plus a status column (Non suivi / Non valorisé), keeping XLSX cells numeric.
- Lots, serial numbers and expiry: out of scope (D-C9).
