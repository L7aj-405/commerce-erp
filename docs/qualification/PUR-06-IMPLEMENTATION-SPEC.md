# PUR-06 — Purchase costs, cost history and stock valuation: implementation specification

Status: **written** (2026-12-26), from the owner's Block B authorisation (D-C1..D-C6 approved directions). Source scope:
`PUR-INV-00-MASTER-ROADMAP.md` §4 "PUR-06" (R-16, I-7). Branch `feat/procurement-inventory-lifecycle`, baseline `08e1876`
(Block A checkpoint). Sub-rules that the approved directions leave open are listed in §0 as P6-* defaults: they are applied
and documented, and none of them changes an approved direction.

## 0. Approved directions and derived rules
| ID | Approved direction (owner) | Implementation rule |
|---|---|---|
| D-C1 | Perpetual weighted-average cost (CMUP) per organisation; transfers preserve cost | One cost state per (organisation, variant). Every inbound valued movement recomputes the average; outbound movements are valued at the average at posting and never recomputed (I-7). Transfers are valued at the average on both legs, net zero, and never change the state |
| D-C2 | Invoice price differences through auditable valuation adjustments; eligible portion to remaining stock, consumed portion to expense; exact rules for overlapping receipts; closed periods and history preserved | §2.4: price-difference matching per PO line (invoice quantity × received quantity), coverage rule `stock portion = Δ × min(valued stock, matched qty) / matched qty`, remainder to a price-difference expense; effective date = posting date in an open period; past entries never edited |
| D-C3 | Supplier-return valuation at current average, original purchasing / credit references kept, difference explicit; reservation DB constraint deferred | Applied in PUR-07. PUR-06 applies the same rule to the GRN reversal (`supplier_receipt_reversal`): outbound at the average, `variance = original receipt value − value at average` recorded on the entry as expense. No `reserved ≤ on_hand` constraint is added |
| D-C4 | L2 authorised opening valuation at an explicit cut-off, L1 unvalued fallback; unknown never zero | Legacy stock enters the state as **unvalued quantity** (L1) at the first post-deploy movement. An opening declaration (prepared, approved by another user) converts unvalued quantity into valued quantity (L2). `0.0000` cost only with the explicit `zero_declared` flag |
| D-C5 | Original currency, rate snapshot, effective date, base amount preserved | Purchase orders and supplier invoices get an optional `exchange_rate` (to the base currency `config('platform.currency_code')`) and `exchange_rate_date`; each valuation entry stores original currency, original unit cost, rate, effective date and base amount. A foreign-currency document without a rate gives an **unvalued** receipt (`missing_exchange_rate`), never a guessed rate |
| D-C6 | Landed costs out of PUR-06; freight and charges separate; future extension | Purchase cost = PO line net HT price (`unit_price × (1 − discount_rate/100)`), VAT excluded. PO freight, invoice expense lines (`cost_nature = expense`) and other charges are **excluded** from valuation and listed as "exclusions" on the valuation report. Entries carry `cost_component = 'purchase_price'` so a later `landed_cost` component can be added without schema change |
| P6-1 | (derived) Outbound consumption order between unvalued and valued quantity | Outbound movements consume the **unvalued quantity first** (legacy stock is by definition the oldest), then valued quantity at the average. The consumed unvalued part has no value (shown as such, never zero) |
| P6-2 | (derived) Inbound valued at the average (adjustment in, customer return, condition release of a customer return) | Valued at the current average; when none is known (never valued) the quantity enters as unvalued. The last known average is kept when the valued quantity reaches zero |
| P6-3 | (derived) Opening declaration effective date | Entries are effective on the **posting date**; the cut-off date is the declared reference of the cost basis (≤ posting date). Quantities that left the unvalued pool between cut-off and posting are not revalued (history is not rewritten). A posted declaration is reversible only while no later state-changing entry exists for its variants |
| P6-4 | (derived) Quarantine valuation | Goods in quarantine (supplier or customer return) are outside on_hand and outside the valuation until released; the release movement is valued (PO price for supplier quarantine, average for customer returns) |
| P6-5 | (derived) Test Mode | Valuation is live-only. Sandbox movements are never valued; the cost engine is a no-op in Test Mode and valuation pages return 404 there (as PUR-05 live-only pages) |
| P6-6 | (derived) Rounding | bcmath at scale 4 (`Decimal`); line value = `round(qty × unit, 4)` half-up; average = `value / valued qty` (scale 4, display). An outbound that empties the valued quantity takes the **whole remaining value** so no residue remains |

PUR-04 defaults Q-04-1..Q-04-6 (award per line, automatic revision 1, consultation scope, buyer-entered immutable
quotations, WhatsApp click-to-chat, invoice attachments unchanged) stay as implemented pending confirmation. None of them
touches costs, receipts, payables or valuation: **none blocks Block B**. PO prices (Q-04-1 award) are only the cost basis
through the PO line, which PUR-06 reads as is.

## 1. Current state (verified at 08e1876)
- No valuation exists: `inventory_movements` has no cost columns; there is no cost state, no history table.
- Movement writers (10): `AdjustInventoryAction`, `OpeningStockAction`, `TransferInventoryAction`,
  `ReceivePurchaseOrderStockLineAction`, `ReceiveProcurementAction`, `ReceiveCustomerReturnAction`,
  `InventoryReservationManager` (consume, consumeQuantity), `ReturnConditionStock::inspect`,
  `ReverseGoodsReceiptAction`, `ResolveSupplierQuarantineAction` (release).
- `product_variants.purchase_price` (editable catalogue price, `product_cost.*` permissions, cost import) is a catalogue
  reference, **not** a valuation (D-A9: never inferred into history).
- PO lines: `unit_price` (nullable), `discount_rate`, `tax_rate`, `line_total_ht`; PO header `currency_code`, no rate.
  Supplier invoice lines: `unit_price_ht`, `quantity`, `cost_nature` (inventory | expense), `purchase_order_line_id`.
- Base currency: `config('platform.currency_code')` (MAD). No exchange-rate data anywhere.

## 2. Target model
### 2.1 Tables (additive, live only)
- `inventory_cost_states` — one row per (organisation, variant): `valued_quantity`, `unvalued_quantity`, `total_value`,
  `average_cost` (nullable: never valued), `last_entry_id`, `row_version`, timestamps. Lock level 11 (ascending variant id).
- `inventory_valuation_entries` — immutable ledger (model forbids update/delete), the single source of value:
  `entry_type` (movement | opening_declaration | opening_reversal | price_adjustment | price_adjustment_reversal),
  `inventory_movement_id` (unique, nullable), `product_variant_id`, `warehouse_id` (nullable), `effective_date`,
  `cost_source` (po_price | invoice_price | declared_opening | zero_declared | average | transfer | unvalued),
  `cost_component` (purchase_price), `affects_state` (false for transfers), `quantity` (signed movement quantity),
  `valued_quantity_delta`, `unvalued_quantity_delta`, `unit_cost` (base, nullable), `value_delta` (base, signed),
  `expense_amount` (signed: consumed price difference, reversal / return variance), `currency_code` (original),
  `original_unit_cost`, `exchange_rate`, `exchange_rate_date`, `unvalued_reason` (legacy | missing_price |
  missing_exchange_rate | no_average), `purchase_order_line_id`, `supplier_invoice_line_id`, `inventory_opening_valuation_line_id`,
  `reverses_entry_id`, snapshot after (`valued_quantity_after`, `unvalued_quantity_after`, `value_after`, `average_after`),
  `created_by_user_id`, `created_at`.
- `inventory_opening_valuations` (VO-000001 per organisation; `cut_off_date`, `status` draft → approved(posted) | reversed |
  cancelled, prepared / approved / reversed by-at, `reason`, `reversal_reason`) → `inventory_opening_valuation_lines`
  (variant, `quantity`, `unit_cost`, `zero_declared`, `note`). Number sequence `inventory_opening_valuation_sequences`.
- `purchase_orders.exchange_rate` / `exchange_rate_date`, `supplier_invoices.exchange_rate` / `exchange_rate_date`
  (nullable; required by validation only when the document currency differs from the base currency).

Choosing a ledger table instead of columns on `inventory_movements` (roadmap wording) keeps movements and their sandbox
mirror unchanged, gives legacy movements an explicit "no valuation row = legacy, unvalued" meaning, and holds the
non-movement value changes (declarations, price adjustments) in the same ledger, so **state = Σ entries** (I-7).

### 2.2 Cost engine (single writer)
`App\Services\Inventory\Valuation\InventoryCostEngine` is the only class that writes `inventory_cost_states` and
`inventory_valuation_entries` (architecture test). API:
- `lockStates(Organization, int[] variantIds)` — ascending, creating missing states (lazy L1 initialisation:
  `unvalued_quantity = Σ on_hand(variant)` before the current transaction's movements, via `insertOrIgnore` then
  `FOR UPDATE`).
- `recordMovement(InventoryMovement, CostBasis)` — called by every writer right after `$movement->save()`.
  `CostBasis`: `purchase(PurchaseOrderLine)` (PO net price, rate snapshot), `average()`, `transfer()`,
  `declared(unit, zeroDeclared)`, `reversalOf(PurchaseOrderLine)` (outbound at average + variance against the line's
  received unit cost). No-op in Test Mode (sandbox table).
- `matchPurchaseLine(PurchaseOrderLine)` — price-difference matching (§2.4) after a receipt or a quarantine release.
- `matchInvoice(SupplierInvoice)` / `unmatchInvoice(SupplierInvoice)` — at approval / void of an approved invoice.
- `postOpeningValuation` / `reverseOpeningValuation`.

### 2.3 Valuation per movement type
| Movement | Direction | Basis |
|---|---|---|
| `supplier_receipt` (PO stock line, sales-order receipt with a PO line, supplier-quarantine release) | in | PO line net price × rate (`po_price`); missing price / rate → unvalued with reason |
| `supplier_receipt` without PO line (legacy procurement path) | in | unvalued (`missing_price`) |
| `opening` (OpeningStockAction) | in | declared unit cost when given (`declared_opening`, `zero_declared` only with the flag), else unvalued |
| `adjustment_in`, `customer_return` (receipt and condition release) | in | average (P6-2) |
| `adjustment_out`, `reservation_consumed` | out | P6-1: unvalued first, then average |
| `supplier_receipt_reversal` | out | as outbound + `expense_amount = q × received unit cost − value at average` |
| `transfer_out` / `transfer_in` | out / in | `transfer`: same split and unit on both legs, `affects_state = false` |

### 2.4 Invoice price differences (D-C2)
Per PO line L and each approved invoice line I (`cost_nature = inventory`, `purchase_order_line_id = L`):
- `received(L)` = Σ valued receipt quantity of L net of reversals (entries with `purchase_order_line_id = L`, movement types
  supplier_receipt / supplier_receipt_reversal, `cost_source = po_price`).
- `matched(L)` = Σ price-adjustment quantities of L (net of reversals); `matched(I)` likewise for I.
- Matching runs FIFO over approved invoice lines (approval time, then id): `q = min(I.quantity − matched(I), received(L) −
  matched(L))`. For each q > 0: `received unit cost(L)` = Σ value / Σ quantity of L's valued receipts net of reversals;
  `invoice unit cost` = `unit_price_ht × invoice rate`; `Δ = invoice unit − received unit`; `D = round(q × Δ, 4)`.
- Coverage: `S` = current valued quantity of the variant; `stock portion = round(D × min(S, q) / q, 4)`, bounded so the
  state value never becomes negative; `expense_amount = D − stock portion`. A price-adjustment entry is written even when
  Δ = 0 (records coverage). Price adjustments never change quantities.
- Triggers: invoice approval (after the status swap) and every valued receipt / release on L (receipt after invoice).
- Void of an approved invoice (only possible before any payment): one `price_adjustment_reversal` per adjustment entry,
  coverage recomputed with the current S; the quantities become unmatched again.
- Overlapping receipts (several POs / prices interleaved): CMUP pools them; the coverage rule above is applied at the moment
  the difference becomes known — the accepted moving-average convention (no lot tracking, D-C9).
- Effective date: the posting date (approval / receipt), in an open finance period (`FinanceClosedPeriodGuard`); no past
  entry is ever edited.

### 2.5 Reports and pages
- **Valorisation du stock** (`inventory.valuation.view`): per variant — total quantity, valued quantity, unvalued quantity,
  average, value; totals exclude unvalued quantities and show a warning with their count; filter by warehouse shows
  `on_hand(w) × average` labelled "estimation au CMUP organisation"; as-of date (Σ entries with `effective_date ≤ date`).
  Exclusions panel (D-C6): freight and expense lines of approved invoices in the period, listed, not valued.
- **Stock non valorisé** (worklist): variants with unvalued quantity, reason, last movement; action "Déclarer une valorisation
  d'ouverture".
- **Ouvertures de valorisation**: list, draft form (lines from the worklist, unit cost, zero-declared checkbox, note,
  cut-off date), approve (other user), reverse.
- **Historique des coûts** (product page, `product_cost.view`): PO prices placed, receipt costs, invoice prices, average after
  each entry, adjustments with stock / expense split, source document links.
- **Movement journal**: unit cost, value and source columns when the user has `product_cost.view` (hidden otherwise).
- **Export Studio**: `inventory_valuation`, `inventory_valuation_entries`, `purchase_price_differences` (same queries as the
  screens, export = screen).

## 3. Database (additive)
Migrations `2026_12_30_000001_create_inventory_valuation_tables.php` (states, entries, opening valuations + lines +
sequence, rate columns) and `2026_12_30_000002_provision_inventory_valuation_permissions.php`. No sandbox mirrors (P6-5).
Registered in `OrganizationBackupSchema`, `OrganizationDataResetBundleRegistry`, dependency graph, selective reset
(inventory category), `OrganizationDataResetSequenceGuard` (opening valuation sequence).

## 4. Tasks (dependency order; each a separate commit)
| Task | Content | Owner |
|---|---|---|
| T01 | Schema, models (immutable entry), enums, permissions, registries | Opus (schema) + Sonnet (registries) |
| T02 | `InventoryCostEngine`, `CostBasis`, state locking and lazy initialisation | Opus |
| T03 | Wire the 10 writers (CostBasis per movement), multi-line pre-locking | Opus |
| T04 | Price-difference matching on approval / receipt / release / void | Opus |
| T05 | Exchange-rate fields on PO and supplier invoice (form, validation, presenter) | Sonnet |
| T06 | Opening valuation actions, controller, routes | Opus + Sonnet |
| T07 | Queries: valuation, unvalued worklist, cost history, journal columns; Export Studio reports | Sonnet |
| T08 | UI pages and product cost history (FR + AR) | Sonnet |
| T09 | Tests (engine unit cases, feature tests, architecture single-writer + lock order), race script | Sonnet, reviewed by Opus |

## 5. Permissions and audit
- New: `inventory.valuation.view`, `inventory.valuation.declare` (prepare / reverse openings), `inventory.valuation.approve`
  (approve openings; approver ≠ preparer). Existing `product_cost.view` gates every cost figure in product and journal pages.
- Audit: `inventory_cost.opening_declared`, `inventory_cost.opening_approved`, `inventory_cost.opening_reversed`,
  `inventory_cost.opening_cancelled`, `inventory_cost.revalued` (per invoice approval / void with its entries).
  Movement valuation is audited by the immutable ledger itself (no audit row per movement).

## 6. Invariants and lock order
- V-1 `state.valued_quantity + state.unvalued_quantity = Σ on_hand(variant)` over live warehouses.
- V-2 `state.total_value = Σ value_delta` of `affects_state` entries; `valued/unvalued = Σ deltas` likewise.
- V-3 `valued_quantity ≥ 0`, `unvalued_quantity ≥ 0`, `total_value ≥ 0`; `total_value = 0` when `valued_quantity = 0`.
- V-4 Every movement created after deployment has exactly one entry; legacy movements have none.
- V-5 Transfer pairs net to zero value.
- V-6 `matched(L) ≤ received(L)` and `matched(I) ≤ I.quantity`.
- Lock order: cost states at level 11 (after balances and reservations, before finance and sequences), ascending variant id;
  multi-line writers (GRN posting, reversal, multi-line transfer, invoice approval / void) pre-lock all their states first.

## 7. Regression and tests (prepared, owner executes)
Unit: CMUP cases (100 then 120 → 110; outbound at average; emptying takes whole value; unvalued first; transfer neutral;
reversal variance). Feature: receipt valuation from PO price; foreign currency with / without rate; unvalued legacy
initialisation; opening declaration approve / four-eyes / reverse guard; invoice higher than PO with full stock and with
half sold (stock / expense split); receipt after invoice; void restores; Test Mode no-op; permissions (cost columns hidden).
Architecture: single writer; every movement writer calls the engine. MySQL race: two receipts of the same variant updating
one average; invoice approval vs receipt on the same PO line.

## 8. Manual UAT (owner)
1. Article with legacy stock 10 → "Stock non valorisé" lists 10 units (legacy).
2. Declare an opening at 80/unit for the 10, approve with another user → value 800, average 80.
3. Receive 10 at 100 → average 90; receive 10 at 120 → average 100 (3 000 / 30).
4. Sell 15 → value 1 500, average 100.
5. Approve the invoice of the 120 receipt at 125 → Δ 5 × 10 = 50; stock 15 ≥ 10 → +50 to stock, average 103.3333.
6. Journal shows unit cost / value / source; product page shows the cost history; valuation export = screen.
Negative: a user without `product_cost.view` sees no cost; the preparer cannot approve their own opening; a foreign-currency
PO without a rate gives an unvalued receipt listed in the worklist.

## 9. Migration notes
Additive. Existing stock is not valued by migration (no backfill): the first movement after deployment initialises the
variant state with its whole stock as unvalued; owners then declare openings. Rollback (`down`) refuses to drop tables that
hold entries.

## 10. Implementation notes (filled as tasks land)

Commits: `a448cff` T01 · `49830fa` T02 · `34209c8` T03 · `7edd7b1` T04 · `36457d4` T05 · `cf12315` registries ·
`872cba7` initialisation entry · `9e57552` T06/T07 backend · `27540b9` T07 exports/journal · `f899374` fix · `82f23f1` T08 ·
`b94d45c` T09. Nothing executed: all validation pending (see `PUR-INV-TEST-REGISTER.md`).

- **Initialisation entry (V-2).** A state created lazily with legacy stock writes an `initialisation` entry (unvalued, reason
  `legacy`), so a state is always the sum of its entries and as-of reports are complete from the deployment date onward.
- **Customer return restock** now locks balances and cost states before the movements (deadlock avoidance). State locks taken
  before reservation rows are safe because the balance lock dominates both.
- **Written-off supplier quarantine** is never valued; its invoiced quantity stays unmatched (no stock to revalue).
- **Foreign-currency PO without a rate** is allowed with a warning; its receipts are unvalued (`missing_exchange_rate`).
  Approval of a foreign-currency invoice requires its rate. Orders created from a sales order carry no rate until edited as
  draft (a sales-order PO placed directly stays unvalued: documented limitation, Block C follow-up).
- **Reversal variance** uses the line's average received unit cost per variant (net of earlier reversals); a GRN reversal and
  a PUR-07 supplier return take valued units first (they undo a valued receipt), every other outbound drains unvalued first.
- **Closed periods.** Matching at receipt time is skipped while today's month is closed (picked up at the next receipt or
  approval in an open period); at approval and void it fails. Entries take `effective_date` from the movement's
  `occurred_at`: a backdated movement changes the as-of figure of a past month exactly as it changes the movement ledger —
  finance postings are unaffected (no ledger here). Accepted limitation, listed in the handover.
- **Concurrency (fix `f899374`).** Matching reads are share-locked reads: under REPEATABLE READ a plain read returns the
  snapshot, which can predate a receipt / approval committed while the transaction waited. All callers serialise on the PO
  lines (level 5) — receipts, approval and void — so the locking reads never wait on one another.
- **Opening reversal** restores the average known before the declaration (a cancelled cost never survives as the last
  average).
- **Exports = screens**: the three reports need exactly the screen permissions (Export Studio rule) and are live only. The
  generic `ExportStudioTest` provider skips `purchase_price_differences` (its fixture has no matched invoice);
  `ValuationExportsPur06Test` covers every template of it.
- **Cost history on the product page** is a link to the journal filtered on the product.
- **Navigation manifest**: `tests/fixtures/navigation-manifest.json` must be regenerated by the owner
  (`UPDATE_NAV_MANIFEST=1 npm run test:frontend`); `navigation-registry.test.ts` was updated.
- **Opening form** is opened from the unvalued worklist (selected articles prefilled); a draft can change or remove lines,
  not add new ones (add them by a new declaration).
