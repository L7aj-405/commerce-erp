# UX-19 — Financial context, dates and persistent filters

## Root causes
| Finding | Root cause |
|---|---|
| UX-01 / UX-02 (overdue 28,738 vs 4,955 vs 23,783) | Overview and Créances/Balance âgée evaluated aging at the END of the reporting month (`$period->end`, e.g. 31/12) while the forecast used today (and one path used wall-clock `Carbon::now()`). Debt due 10/12 was therefore "overdue" at 31/12 beside a forecast that still expected it. Arithmetic was correct; time contexts were mixed. |
| UX-04 (terminology) | "Ventes HT (nettes de retours)" and "Ventes (nettes d'avoirs)" sat side by side under one word, with different recognition bases (return receipt date vs credit-note date) and VAT bases; "à la fin de la période" labelled balances. |
| UX-53 (month reset) | Sidebar/tab/shortcut links carried no filters; each page defaulted to the current month. |

## Conventions
- **Activité mensuelle**: flows of the reporting month (`month`).
- **Situation actuelle**: position on the organization's business today (default for operational views).
- **Situation à date**: explicit past `as_of`; **Projection**: explicit future `as_of` ("would be overdue then", never "overdue now").
- Month and `as_of` are independent. `as_of` is never remembered; month/store are remembered per session+organization (`PersistFinanceContext`), explicit URL values always win, the current month is not remembered, a remembered store must belong to the organization, controllers still authorize.
- Month restored on: Synthèse, Facturation, Encaissements, Créances (carried, not applied), Journal, Rapports, Ventes, CA encaissé. Not on Comptes, Crédit, Avances, Instruments (current-position registers).
- Aging export uses the same `as_of` as the page.

## Definitions (unchanged calculations)
- Ventes TTC nettes d'avoirs = confirmed orders by sale_date − issued credit notes by credit_note_date, same month (`ventesNettesTotal`).
- Ventes commerciales HT = confirmed orders net of *received returns*, after discounts, excl. VAT (`SalesMarginReportService`).
- Retours = goods movement; Avoirs = accounting documents; Encaissements = cash received (not revenue); Remboursements = cash paid out.

## Historical reconstruction (limits)
Receivable services filter invoices, allocations, refunds and credit notes by their own dates, so past positions are reconstructed from dated documents. Later changes to due dates, statuses or cancellations are **not versioned**; the UI says so in the "Situation à date" hint. Exactness for past dates is not claimed.

## Current-state indicators
Advances, pending instruments, credit alerts and the 28-day forecast have no as-of reconstruction. They live in a separate "État courant au {today}" block on the Overview and are never shown as historical balances or projections. Refund obligations follow the position date (today by default) on Overview and Encaissements; month-end accounting reports keep their own dates.

## Dossier comptable
Its page route is in the persistence allowlist (sidebar from Finance clients and Treasury both land on the same route); the export URL is built from the page's effective month/store. Remembered stores are restored only if they are active stores of the organization and the member still has Finance access; the Finance guard is organization-wide by design (no per-store membership), so "revoked" means deactivated/removed store or revoked Finance permission.

## Open business decisions
1. Ventes TTC (credit note date) and HT (return received date) can attribute a return to different months.

## Tests
`tests/Feature/Finance/FinancialContextTest.php` (clock 2026-12-05): due 10/12 not overdue on 05/12, overdue on 31/12; month never moves the position; persistence, foreign-store drop, export parity, invalid date.
Browser: desktop FR light only. Arabic RTL, dark and mobile were NOT browser-verified (the tool cannot narrow the viewport); the components use theme tokens and logical layout.
