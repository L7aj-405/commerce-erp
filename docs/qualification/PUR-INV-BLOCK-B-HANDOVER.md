# PUR & INV — Block B handover (PUR-06, PUR-07, PUR-08)

Branch `feat/procurement-inventory-lifecycle`, from the Block A checkpoint `08e1876`. Canonical repository, no worktree,
upstream unset, nothing pushed. Every commit was reviewed by the lead agent; **nothing was executed** (no test suite, MySQL
race, TypeScript check, build or browser session). All validation below is pending and owned by the owner.

## A. Implementation summary

### PUR-06 — purchase costs, cost history, stock valuation (D-C1, D-C2, D-C4, D-C5, D-C6)
- Perpetual weighted average (CMUP) per organisation and variant: `inventory_cost_states` (one row) and the immutable
  `inventory_valuation_entries` ledger; a state is always the sum of its entries (legacy stock = `initialisation` entry).
- Single writer `InventoryCostEngine`: every movement writer values its movement; transfers keep cost; unknown cost is
  **unvalued**, never zero; consumption drains unvalued quantity first (except reversals and supplier returns).
- Invoice price differences on approval / void: stock portion = D × min(valued, q) / q, the rest to expense
  (`purchase_price_difference` entries); closed periods and historical records untouched.
- Opening valuations (L2) with four-eyes approval and reversal; L1 unvalued worklist as fallback.
- Exchange-rate snapshot (currency, rate, date, base amount) on purchase-order and supplier-invoice drafts.
- Landed cost stays outside: freight and purchasing charges are separate expenses, the exclusion is explicit on reports.
- Screens: stock valuation (as of a date), unvalued worklist, valuation journal, opening valuations; three exports.

### PUR-07 — supplier returns and credit notes (D-C3)
- Supplier returns (RF-): from stock (out at the current average, variance recorded) or from quarantine (`returned`
  condition rows); resolution `credit` or `replacement`; "Bon de retour" PDF.
- Supplier credit notes (AVF-): return, price (valued through the engine) and other lines; four-eyes approval; void.
- Credit allocations reduce payables; every "still owed" figure is net of credit, `paid` stays cash.
- Reservation DB constraint deferred (D-C3), the write paths already enforce it.

### PUR-08 — supplier advances, settlements, statements, aging, financial exports
- Advances = posted outgoing payments flagged `is_advance`, allocated later (effective date, audited) or de-allocated.
- Supplier statement (opening, dated movements, running balance, closing) and aging as of a date (5 buckets, unallocated
  advances and credits apart).
- Exports: purchase journal, purchase VAT, supplier ledger, supplier-invoice register, installment schedule, aging.
- Supplier page tabs (Relevé, Balance âgée, Avances, Avoirs), advance and multi-invoice payment dialogs, supplier-invoice
  fiche PDF, duplicate-payable warning, accountant dossier supplier parts.

### Root causes corrected during review (all committed)
| Commit | Correction |
|---|---|
| `f899374` | price matching read a stale REPEATABLE READ snapshot; a reversed opening left its cost as the average |
| `e93ab3b` | a receipt could be reversed after a shipped return (stock out twice); credit-note line store / currency / invoice rules; void kept the supplier number; manual obligation edits ignored credit |
| `b29446f` | advance allocation locked payment → obligations, the reverse of payment reversal (deadlock) |
| `8e3ec08` | aging threw on every call (time format); SQLite date comparisons; documents dated unlike the statement; advance before its debt |
| `c2b0994` | duplicate warning called a missing `Decimal::abs` (fatal); advance replay refused; allocation locked all advances of a supplier (deadlock) |
| test fixtures | suppliers of invoice-approving tests had no payment term: approval refuses that |

### Delegation (models actually used)
Opus (lead): specifications, engine, matching, lock order, PUR-07 / PUR-08 actions, statement, aging, accountant parts, every
review and fix. Sonnet subagents: PUR-06 exchange rate, exports, valuation UI, tests and races; PUR-07 HTTP / UI / PDF,
registries / exports / credit netting, tests and races; PUR-08 exports, supplier fiche UI / PDF, tests. Each report was
reviewed; the defects they found were fixed by the lead.

### Accepted limitations (owner to confirm)
- A backdated movement changes past valuation figures like it changes the movement ledger (INV-02 closure will guard it).
- Matching at approval fails while the current month is closed; a reversal takes valued units first.
- Purchase orders created from a sales order carry no exchange rate until edited.
- Credit notes are not switched off with the supplier-invoice feature switch; returns have no "credited" status (derived).
- No credit-note PDF; no e-mail of the supplier-invoice fiche (no send flow exists for it).
- A finance-only data reset leaves `supplier_return_lines.credited_quantity`: reset suppliers and finance together.
- Statement: manual obligations show their current planned amount; viewers restricted to some stores do not see records
  without a store; immediate allocations of a backdated advance or payment may predate the debt.
- Supplier tabs list at most 200 advances / credit notes; payment dialogs offer at most 500 open debts.

## B. Automated test checklist (owner, sequential)
Working directory: repository root. PHP 8.4 (Laragon). Back up `commerce_erp` before migrating.

1. **Migrations**: `php artisan migrate --pretend`, then `php artisan migrate` — Block B adds `2026_12_30_000001/2`,
   `2026_12_31_000001/2`, `2027_01_02_000001` (additive; `down()` refuses when data exists).
2. **New regression tests**: the PUR-06, PUR-07 and PUR-08 rows of `PUR-INV-TEST-REGISTER.md`, in that order.
3. **Affected features**: `php vendor/bin/phpunit tests/Feature/Inventory tests/Feature/Procurement tests/Feature/Finance tests/Feature/Returns tests/Feature/Contacts`.
4. **Architecture / tenant**: `php vendor/bin/phpunit tests/Unit/Architecture tests/Feature/Security tests/Feature/DataReset tests/Feature/Backup tests/Feature/Sandbox`.
5. **Formatting**: `php vendor/bin/pint --test` on the Block B files (pre-existing issues remain in `routes/web.php`,
   `DocumentPdfService.php`, `SupplierInvoicePresenter.php`).
6. **Frontend**: `$env:UPDATE_NAV_MANIFEST=1; npm run test:frontend; Remove-Item Env:UPDATE_NAV_MANIFEST` (new Valorisation,
   Retours fournisseurs, Avoirs fournisseurs entries: review and commit the manifest), then `npm run test:frontend`,
   `npx tsc --noEmit`, `npm run build`.
7. **MySQL**: `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --filter "Pur06|Pur07|Pur08"`.
8. **Races** (local `*_test` database): the five Block B scripts in the register; each exits 0, deadlocks +0.
9. **Reconciliation**: the SQL checks of the PUR-06, PUR-07 and PUR-08 rows (0 mismatches).

Expected: all green. A failing `_bug_probe` test means the corresponding fix did not take.

## C. Manual browser UAT (owner) — `composer run dev`, http://localhost:8000, existing users
| ID | Path | Steps | Expected | Failure |
|---|---|---|---|---|
| B-01 | Achats › Commande → Réception | PO 10 × 100, receive 10 | Valorisation: 10 at 100, value 1 000 | value 0 or missing |
| B-02 | Facture fournisseur | invoice 10 × 110, approve | +100 to stock (coverage), entry `purchase_price_difference` | difference absent or doubled |
| B-03 | Vente 4 units, then facture at 120 | approve | stock part 6/10 of D, rest in expense column | full difference to stock |
| B-04 | Valorisation › Non valorisés | declare an opening at a cut-off date, approve with a second user | unvalued becomes valued; same user cannot approve | self-approval allowed |
| B-05 | Commande (devise EUR) | rate 10.85 dated today | rate stored, base amounts shown | rate lost |
| B-06 | Commande → Retour fournisseur | return 3 from stock (credit), ship, print Bon de retour | stock −3 at the average, variance shown, PDF opens | stock unchanged / second exit allowed |
| B-07 | Réception of B-06 | try to cancel the receipt | refused with the return number | reversal accepted |
| B-08 | Avoirs fournisseurs | credit the return, approve (2nd user), allocate to an installment | installment remaining drops; payment dialog limits to the new remaining | payment over remaining |
| B-09 | Fournisseur › Avances | record advance 500, allocate 300 to an invoice, de-allocate 100 | available 500 → 200 → 300; audit rows | over-allocation |
| B-10 | Fournisseur › Relevé | range covering B-08/B-09 | opening + movements = closing; next range opens at that closing | discontinuity |
| B-11 | Fournisseur › Balance âgée | as of today and as of a past date | buckets match due dates; past date excludes later payments | later payment counted |
| B-12 | Situation mensuelle › nouvelle obligation | same supplier and amount as an invoice installment | warning, "Enregistrer quand même" records | silent duplicate |
| B-13 | Export Studio | the 6 PUR-08 + 3 PUR-06 + 2 PUR-07 reports, PDF and Excel | open, totals per currency | mixed currencies / 500 |
| B-14 | Dossier comptable | month of B-02, supplier parts checked | journal, VAT, register, pieces in the ZIP | ZIP broken |
| B-15 | Arabic (RTL) | repeat B-06, B-09 screens in Arabic | translated, mirrored | raw keys |
| B-16 | Test Mode | open valuation, returns, credit notes, advances | 404 / hidden | live data reachable |
Negative cases: a member without `product_cost.view`, `supplier_invoices.view` or `finance.outgoing_payments.manage` gets 403
on each corresponding page or action; another organisation's ids answer 404.

## D. Local status
- Branch `feat/procurement-inventory-lifecycle`, HEAD at the commit adding this file; working tree clean apart from the
  untracked documents that are not part of this work (`docs/phase-1-foundation/*`, `docs/product-audit/`, `docs/sprint-1/`,
  `docs/finance/fc-03.2/staging-uat/`, `phpunit.mysql.local.xml`).
- Pending: migrations (5), frontend rebuild, navigation manifest regeneration.
- Start: `composer run dev`. No worktree was created; nothing to clean up.

## Block C readiness (INV-01, INV-02)
| Item | State |
|---|---|
| INV-01 dependencies (PUR-02, PUR-05 `occurred_at`) | implemented, unvalidated |
| INV-01 posting path (`AdjustInventoryAction`, locker levels 9/12, cost engine) | ready; count variances will be valued through the engine (unvalued when cost unknown) |
| D-C7 counter / approver segregation | direction approved; **variance thresholds** (quantity / value requiring approval) still to state |
| D-C9 lots / serials / expiry | out of scope, confirmed |
| INV-02 dependencies (PUR-06 ledger with `effective_date`, INV-01) | PUR-06 ready; INV-01 first |
| D-C8 year-over-year layout | **blocker for INV-02 reports**: the owner's comparison workbook is not in the repository — provide it |
| A-04 `reserved ≤ on_hand` constraint | deferred (D-C3); INV-02 migration can add it after the owner's data check |
| Inventory period closure | will also close the PUR-06 "backdated movement" limitation |

Recommendation: validate Blocks A and B (register + UAT above) before starting INV-01, so count postings build on a
verified valuation; send the D-C7 thresholds and the D-C8 workbook with the go-ahead.

IMPLEMENTATION COMPLETE — AWAITING USER VALIDATION
