# FC-03.3-F — Monthly financial reporting and accountant package

Branch `feat/fc-03-3-monthly-accounting-package` (from `origin/staging` fc9360d). Reuses Finance → CA encaissé, the invoice
register and the monthly situation; no new accounting module, no migration, no change to any issued document.

## 1. Confirmed defects (before)

| # | Finding | Evidence |
|---|---------|----------|
| D1 | `FinanceCaEncaisseService` joins `payment_allocations`: only allocated payments, never executed refunds (`payment_refunds`). | `baseQuery()` |
| D2 | The same service **excludes unallocated customer advances** (payments with no allocation), while the Situation mensuelle "Encaissements" (`FinanceMonthlyReportService::encaissementsTotal`) sums every posted payment. The two totals diverge as soon as an advance exists. | both services |
| D3 | `FinanceCaEncaisseFullPackageExport` aborted 422 when no issued invoice was linked to the period, even with genuine advances or refunds. | `abort_if($invoices->isEmpty())` |
| D4 | Both refund actions (`RefundPaymentAction` for cancellation, `RefundCustomerReturnAction` for returns/exchanges) copied the original payment's method and financial account. A bank receipt refunded in cash was booked as a bank outflow. | actions |
| D5 | A cheque keyed directly as a `Payment` (method `cheque`) is booked as received money immediately and skips the customer instrument lifecycle (`received → in_portfolio → submitted → cleared`). The lifecycle only creates a Payment on *clearing*. | `ManageCustomerInstrumentAction` docs |

D5 is **reported, not changed** (no silent policy change). The register tags such rows
"Chèque saisi directement (hors cycle de compensation)" and "Chèque compensé · n°" for cleared instruments; legacy cheques are never reclassified.

## 2. Concepts kept separate

Customer cash flow (gross collections / executed refunds / net) is the register's job. Invoicing (invoiced, credit notes, net)
and position (receivables, refund obligations, unapplied payments, pending instruments) come from the unchanged
`FinanceMonthlyReportService::situation()`. A credit note is never presented as a refund, an unconfirmed instrument is never
bank money. The legacy "CA encaissé" allocation view stays available under « Détail des produits vendus » with its meaning unchanged;
no other dashboard was touched.

## 3. What was implemented

- `FinanceCustomerMovementRegister` — transaction-grain UNION of posted `payments` (in, on `payment_date`) and posted
  `payment_refunds` (out, on `refund_date`); one row per transaction (never per line/allocation/order), batched enrichment,
  filters (account, method, direction, type), totals by account/method, pending customer instruments, count of corrected
  (reversed) payments. Reconciles exactly with the monthly situation.
- `RefundDestinationResolver` + optional `financial_account_id` / `method` on both refund actions, the return and exchange
  controllers. Same validation as an incoming payment (same organization, active account, same currency, method accepted by the
  account). Defaults to the original method/account. Idempotent replays reject a different destination. Audit now records
  original and actual method/account. Permissions (`payments.refund`), closed-period guard and locks unchanged.
- `FinanceAccountingDocumentSelector` — issued-in-month documents vs older documents referenced by the month's movements,
  deduplicated, nothing fabricated.
- `FinanceAccountantWorkbookExport` — 5 sheets: Résumé · Mouvements clients (no merged cells, numeric amounts, real dates,
  auto-filter, frozen header, totals outside the filter) · Factures et avoirs · Avances et instruments · Comptes et modes.
- Full ZIP: dossier workbook + legacy `CA_Encaisse` workbook, `Factures_PDF/` and `Factures_Excel/` (layout kept for issued
  documents), `Documents_references_hors_mois/` for older referenced documents, `Manifeste.csv`, `Perimetre.json`.
  Months with only advances / only refunds / no invoice export normally. Limit of 500 documents unchanged. Route
  `finance.ca-encaisse.export.dossier` returns the workbook alone. Read-only.
- UI (`Finance/CaEncaisse`): three headline cards (gross, refunds, net), account/method/direction/type filters, compact
  movement table and mobile cards, prominent **Exporter le dossier comptable** menu, FR/AR strings, logical properties and `dir="ltr"` money islands.

## 4. Before / after example

| | Before | After |
|-|--------|-------|
| Nov: 10 000 bank transfer + 2 000 unallocated advance | CA encaissé 10 000 (advance missing) | Gross 12 000, 2 rows |
| Dec: 10 000 refunded in cash | not visible | Refund 10 000 on *Caisse* (cash), original `PAY-000001`; net −10 000 |
| Bank vs cash | refund would have hit the bank account | Banque +10 000 (Nov), Caisse −10 000 (Dec), both months net 0 |
| Pending cheque 400 | n/a | listed under « Avances et instruments », not in gross |

## 5. Verification

- New: `tests/Feature/Finance/FinanceMonthlyAccountingPackageTest.php` (10 tests): prior-month receipt/current-month refund
  with a different method and account, default refund unchanged, destination validation, multi-line order and multi-allocation
  payment not multiplied (and equal to the Situation figure), unallocated advance then allocation not double counted, pending vs
  cleared cheque, filters + tenant isolation, advance-only ZIP without invoice, five-sheet workbook, page props/store scope/export route.
- Regression (sqlite, local): CA encaissé service/ZIP/Excel merge, FinanceExport, BusinessDateTimezone, CustomerReturnWorkflow,
  CustomerExchangeWorkflow, ExecutiveDashboard — 99 tests green after restoring the package layout contract.
- `npx tsc --noEmit` clean; `npm run test:frontend` 154/154.
- **Not run locally:** MySQL (local server was down) — to be covered by CI MySQL job; concurrency and the full suite are left to CI.
  No browser screenshots were taken in this session.

## 6. Remaining accounting decisions

1. Cheque policy: whether a directly-keyed cheque payment should be forced through the instrument lifecycle (FC-03.4 scope).
2. Cancellation refunds (`CancelSalesOrderAction`) keep the original destination: the action supports an override, but the
   cancel dialog has no destination picker yet; the return and exchange refund endpoints accept `financial_account_id` / `method`.
3. No available-balance check exists for customer refunds on any account (only supplier outflows are bounded); not introduced here.
4. No standalone refund receipt PDF exists; the movement register and the credit note (when issued) are the supporting documents.
5. Reversed (erroneous) payments are excluded from collections and only counted; confirm the accountant wants them listed.
6. Refund-destination picker UI on the return/exchange pages is not part of this slice.
