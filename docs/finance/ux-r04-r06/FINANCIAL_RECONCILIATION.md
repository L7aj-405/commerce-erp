# Financial reconciliation — Accueil, Clients, Balance âgée

## 1. Cause of the 2 000 MAD discrepancy

`FinanceReceivablesService::customerPositionsAsOf()` already computed every figure **per (customer, currency)**, then collapsed a customer
holding several currencies to `null` scalars (correct: they must never be summed) and threw the per-currency figures away.
`CustomerAgingReport` therefore listed such a customer **without amounts and left it out of every total**. The Accueil reads the aging
totals, so it inherited the exclusion; the 2 000 MAD was the MAD part of one multi-currency QA customer.

This was an aggregation / presentation choice, not an accounting rule, so it was fixed without touching the financial engine.

## 2. What changed

| Component | Change |
|---|---|
| `customerPositionsAsOf` | Additionally returns `by_currency`. Scalars of a multi-currency customer stay `null`. No SQL or rule changed. |
| `CustomerAgingReport` | One row per (customer, currency), flagged `multi_currency`; each currency feeds its own total. Page and CSV/XLSX export follow. |
| `CustomerFinancialPositionService` | `by_currency` for multi-currency customers, under the same permission and store visibility as the scalars. Status is `overdue` when any currency is overdue (it read `normal` before — a defect). |
| Register views | `En retard`, `Avances et remboursements`, `À traiter` judge a multi-currency customer on its per-currency figures. |
| Accueil | Multi-currency customers are in the totals. Opening-balance debt is shown on its own line. |
| Manual reminders | **Unchanged**: multi-currency customers are still not reminder targets (one reminder cannot carry two currencies). |

Never done: adding currencies, converting, or showing a missing figure as zero.

## 3. Concepts (they are not all the same figure)

| Figure | Definition | Opening balance | Store filter |
|---|---|---|---|
| Accueil « Reste à encaisser » | open invoice balances + unbilled order balances | **No** — shown apart | yes |
| Balance âgée total | same | No | yes |
| Clients / compte « Total à encaisser » | the above + remaining opening-balance **debt** | Yes | viewer's stores |
| Accueil « soldes d'ouverture » line | positive remaining opening balances | — | no (opening balances carry no store) |

So: `Total à encaisser (Clients) = Reste à encaisser (Accueil, Balance âgée) + soldes d'ouverture`.

## 4. Measured on the isolated QA database (`commerce_erp_ux_r04`, position 2026-12-06)

| Currency | Accueil total / overdue / upcoming / undated | Balance âgée | Clients total | of which opening | Clients − opening − aging |
|---|---|---|---|---|---|
| MAD | 50 318 / 20 250 / 24 668 / 5 400 | identical | 52 518 | 2 200 | **0** |
| EUR | 2 500 / 1 700 / 800 / 0 | identical | 2 500 | 0 | **0** |

Run for all stores and for the single QA store with identical results (the QA data has one store; multi-store isolation is covered by tests).
The register figures were summed by a read-only script over `CustomerFinancialPositionService` (viewer = owner), not by reading the screen.

## 5. Payment promises without an order

A promise may have no `sales_order_id`, so it has no store. Under a store filter it cannot be attributed to that store: it is **not** counted
in `open` / `due`, and is now reported apart (« N sans commande, non rattachée(s) à cette boutique ») instead of disappearing.
Without a store filter it is counted. Test: `FinanceHomeWorkspaceTest::test_open_promises_are_counted_for_the_organization_only_and_due_ones_apart`.

## 6. Tests

`FinanceHomeWorkspaceTest` (multi-currency inclusion, three-way agreement, opening balances, promises, drill-downs),
`MultiCurrencyAccessTest` (visibility, store, organization, status), `CustomerRegisterViewsTest`.

## 7. Open points

- Sorting the register by an amount cannot rank a multi-currency customer (no single figure); it sorts with the unavailable values.
- `refund_obligations` still exists as a scalar that adds currencies (pre-existing); the Accueil uses the per-currency variant.
- Whether opening-balance debt should become part of aging buckets is a commercial/accounting decision. Not changed.
