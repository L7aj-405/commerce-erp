# Mixed-currency totals and the 1 000 MAD overdue difference

Investigation only: no code or rule changed. Evidence from a throwaway SQLite database (scratchpad) seeded with
`LocalVerificationSeeder` + `FinanceQaScenariosSeeder`, business date 2026-12-07.

## A. Overdue 20 250 (aging) vs 19 250 (forecast): legitimate

Reproduced exactly, and the whole difference is one order:

| Field | Value |
|---|---|
| Order | `SO-000010`, Studio Nour SARL, 1 000 MAD |
| Due date | 2026-12-02 (5 days late) |
| Open promise | 1 000 MAD dated 2026-12-07 (today) |
| Second open promise | 500 MAD dated 2026-12-13 (unused: the balance is already covered) |
| Installments | none |
| Aging | overdue (reads the contractual due date) |
| Forecast | week 1 (reads the promise date) |

`CustomerCollectionForecast` documents the precedence: schedule, then open promise, then due date. Aging answers « what is
contractually late »; the forecast answers « when do we expect it ». Both totals include the amount once (50 318 MAD).

Consequences to know, from the code (not separately tested):

- If the promise stays open after its date, the forecast puts the amount back in « overdue ».
- A schedule with dates earlier than the order due date can make forecast overdue **larger** than aging overdue.

**Proposal (presentation only):** on Prévisions, add « dont 1 000 DH en retard, attendus sur promesse ou échéancier », and
label the aging figure « En retard (échéance contractuelle) ».

## B. Totals that add different currencies: confirmed defects

Reproduced for November 2026: « ventes » = **37 150**, which is 34 650 MAD **+ 2 500 EUR**.

Currencies enter through `currency_code` on sales orders and quotations (default `config('platform.currency_code')`; POS
always uses the default). Organizations with one currency are unaffected. Whether any staging or production organization
holds a second currency was **not checked**; read-only check:

    SELECT organization_id, COUNT(DISTINCT currency_code) FROM sales_orders GROUP BY organization_id HAVING COUNT(DISTINCT currency_code) > 1;

(repeat for `payments` and `invoices`).

### Authoritative services

| Area | Service (method) | Consumers |
|---|---|---|
| Monthly sales (TTC) | `FinanceMonthlyReportService::ventesTotal`, `ventesNettesTotal` | `situation()`, Accueil trend, `/finance`, executive dashboard |
| Monthly sales (HT) | `SalesMarginReportService::forPeriod` | Accueil « Ventes » tile, margin reporting |
| Monthly invoicing | `…::facturationTotal`, `creditNotesTotal` | Facturation summary (`invoicingSummary`), Accueil tile, `situation()` |
| Accueil activity | `CustomerFinanceDashboard::build` (`flows`, `trend`) | `Clients/Overview.tsx`. Receipts tile already splits; sales, invoicing and the whole chart do not |
| Movement totals | `FinanceCustomerMovementRegister::totals` | `/finance/ca-encaisse`, accounting package page, workbook, `Perimetre.json`. Only `gross_by_currency` is split; refunds, net, by method are not |
| Accounting package | `FinanceAccountantWorkbookExport` + register + `situation()` | workbook, ZIP |
| Position figures inside `situation()` | `FinanceReceivablesService::totalAsOf`, `invoiceOverpaymentAsOf`, `refundObligationAsOf` (a by-currency variant exists), `unappliedPaymentsTotal` | `/finance`, situation Excel/PDF, workbook |

**Most serious:** the accountant workbook takes the currency of the organization's **first financial account**
(`FinanceAccountantWorkbookExport::currency`) and formats **every amount** with it, including individual rows. A EUR
movement or invoice is printed as MAD in a document sent to an accountant.

Also found, beyond the five areas listed: `CustomerProfitabilityReport` has no currency grouping; the CA-encaissé
exports (`FinanceCaEncaisseService`) have none visible; `ExecutiveDashboardService` reuses the scalar sales figure. These
need the same treatment or an explicit deferral. For margins, whether the cost snapshot is in the sale's currency was
**not verified**.

Already correct and usable as the model: `receiptFlowsByCurrency`, `CustomerAgingReport`, the forecast, the invoice
register totals, `FinanceReportTrends`, `FinancialAccountBalanceService` (no total when currencies differ).

### Proposed presentation

1. Group by `currency_code` in the service that already owns the figure; same tables, statuses, dates and store filter.
2. No exchange conversion, no cross-currency total, no ranking between currencies.
3. One currency: screens and files unchanged.
4. Several: one line per currency on screen; comparisons only within a currency; one chart per currency, or none.
5. Workbook: each row uses its own currency; one total row per currency; a « Devise » column in movement and document sheets.
6. Situation Excel/PDF: one summary block per currency, the reconciliation identity checked per currency.
7. `Perimetre.json`: add `par_devise`; the old scalar keys are `null` when currencies differ.
8. Tests: single-currency figures identical before and after; MAD+EUR fixtures assert each side and that no sum of both
   appears; MySQL targeted run.

This changes numbers shown to multi-currency organizations (they are wrong today) but no financial rule. It needs approval.

## C. Related observation (not a currency issue)

On Accueil, the « Ventes » tile is **HT** (margin service, net of returns) while the chart's « sales » is **TTC net of
credit notes**. Two definitions on one page; see [open decisions](OPEN_DECISIONS.md).
