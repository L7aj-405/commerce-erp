# Phase 03 — Secure Transaction Corrections

Date: 2026-12-01. Branch `hotfix/pos-transaction-integrity`, from `a11ba0e`. Local only: not pushed, merged or deployed.

## 1. Verified architecture

- Posted payments are cancelled, never edited: `ReversePaymentAction` marks them `reversed` (no money moves). A
  refund (`RefundPaymentAction`) is a real outflow with its own record. The two stay distinct.
- Balances, monthly reports, receivables and statements count **posted** payments by `payment_date`. The account
  movement journal shows a reversed payment and a counter-entry dated on the reversal day.
- Invoice-only correction is deliberately disabled (`StartInvoiceCorrectionAction` always refuses;
  `InvoicePolicy::correct` is false). The only supported new invoice version comes from the **commercial correction of
  the Sales Order**, limited to confirmed, undelivered orders without an issued delivery note.

## 2. Payment, account and reference correction

`App\Actions\Payments\CorrectPaymentAction`, offered on the payment page (**Corriger le paiement**) and reachable
from the order's payment list. One transaction:

1. the original is reversed with the reason prefixed "Correction de saisie";
2. a replacement is posted with the **same amount, currency, receipt date, receiver, external reference and notes**,
   the corrected method, account and reference, and the same allocations;
3. both are linked in `payment_corrections` (unique per original, per replacement and per operation id);
4. exchange settlement links are copied to the replacement; draft invoices are updated; the audit entry is written.

The net paid amount is checked inside the transaction and the whole correction rolls back if it would change.
Amount, currency and date are rejected by the request. A change of nothing is refused. Replaying the same operation
returns the same replacement.

**Supported:** posted Production payments of confirmed orders of the active store, in open months, including POS,
order-form and exchange payments, paid, partially paid, delivered or not, invoiced or not. A correction can itself be
corrected.

**Blocked, with a French explanation:**

| Case | Reason |
|---|---|
| Reversed payment; payment with any refund | History that must stay |
| Customer-account payment (advance, settlement) | Allocation history not reproduced by this action |
| Released allocation or opening-balance settlement | Same |
| Payment created by clearing a cheque or instrument | Belongs to the instrument lifecycle |
| Payment matched to an expected collection | Remove the match first |
| Order not confirmed (cancelled, or under commercial correction) or of another store | Not a stable collection |
| Receipt month **or today's month** closed | No reopening, no silent backdating |
| Test Mode | No Test ledger correction |

## 3. Accounting and fiscal treatment

- No refund, no second active receipt, no stock, reservation, fulfilment or order change.
- Method-only correction: the account balance is unchanged. Account correction: the amount moves between accounts and
  total receipts are unchanged.
- The replacement keeps the **original receipt date**: the money was received then. It is shown in the preview and
  audited; `payments.backdate` is not required because no date is chosen.
- As for any reversal, the account movement journal lists the original and the replacement on the receipt date and the
  counter-entry on the correction date. The reconciled balance is exact, but **between those two dates the journal's
  running column shows both** when they are different days. The as-of balance and reports are not affected.
- The finance journal labels the entry "Correction de saisie (écriture remplacée)" with the replacement number.
- Payment numbers are consumed normally. No invoice number, line or amount is touched.

## 4. Documents

| Invoice state | Behaviour |
|---|---|
| None | Nothing to do |
| Draft | "Modalité de paiement" recomputed from posted payments. Hand-written wording is kept unless it names a method that no longer applies |
| Issued | **Never written.** Listed in the correction record; the payment page and invoice page say it must be reviewed |
| Superseded, cancelled | Untouched |

For an issued invoice of an **undelivered** order, the commercial correction produces a new version in the same
invoice family with the corrected method; the original becomes superseded (its stored data is unchanged; its PDF is
then rendered with the existing "REMPLACÉE" watermark). For a **delivered** order there is **no supported corrected
document**: the screen says an accounting decision is required.

## 5. Historical customer inconsistencies

No new mechanism was added, and the Phase 02 refusal stays.

| Case | Path |
|---|---|
| Anonymous order, draft invoice | Phase 02 identification |
| Anonymous order, issued invoice, undelivered | Commercial correction: set the customer, reconfirm, issue a new version |
| Anonymous order, issued invoice, **delivered** (the usual counter sale) | **Blocked** |

**Open product/accounting decision for the blocked case:** whether a delivered, fully paid sale may receive a corrected
document (for example a credit note followed by a new invoice without goods returning), or whether only the
relationship (order and invoice `customer_id`) may be added while the printed snapshot stays. Neither exists in the
approved domain; linking only the order would leave the official invoice outside the customer's receivable history.

Two properties of the existing commercial correction to be aware of: it needs `sales_orders.update` and
`sales_orders.confirm` (not `sales_orders.assign_customer`), and its reconfirmation re-checks credit only when the
total grows.

## 6. Permission

`payments.correct`, granted by migration to the system **Owner only**; assignable in the role editor. Also required:
`payments.view`, the active store and store membership. It grants neither reverse nor refund. Enforced by the policy,
the request and the action. Recalculating a draft summary does not require `invoices.update_draft`: it is derived data.

## 7. Audit and history

`payment.corrected` (original payment): old method, account, reference and status; new ones, replacement id and
number, amount, currency, date, orders, accounting treatment, invoice effects, reason, actor and time.
`invoice.payment_summary_recalculated` per updated draft. Activity timelines show "Erreur de saisie corrigée" and
"Paiement de remplacement" instead of a plain cancellation. The payment page shows the whole correction chain to
anyone allowed to view the payment.

## 8. Remaining payment defaults

| Form | Now |
|---|---|
| Sales Order payment | Placeholder "Modalité de paiement"; account only if sole compatible; blocked with "Veuillez sélectionner une modalité de paiement." |
| Exchange additional payment | Same; the account list is filtered by method |
| Exchange refund, zero-difference exchange | Unchanged; no method asked |

Both server endpoints return the same French message. Not changed, found by the same search: the Finance customer
settlement form (`components/finance/CustomerAccountForms.tsx`) preselects **bank transfer** and the first compatible
account, and supplier payment forms in `Finance/MonthlySituation.tsx` preselect bank transfer. Neither defaults to
cash; both belong to the Finance module under separate development.

## 9. Diagnostics (read-only)

- `php artisan finance:payment-consistency-report [--organization=ID]` — levels `violation` (currency mismatch,
  order payment not fully allocated), `potential` (stale draft summary; issued invoice predating a correction),
  `historical` (account no longer accepts the method; other issued summary differences).
- `php artisan sales:customer-consistency-report [--organization=ID]` — now with a certainty level per finding.

They print identifiers only, change nothing, and presume no cash payment wrong.

## 10. Defects found and fixed during this phase

- The payment page listed no related invoice (the order was read with display columns only). Found in the browser.
- Phase 02: the invoice page could lock customer fields although the order already had a customer.
- Three new queries did not name `organization_id`; the architecture guard caught them on MySQL.
- `CompletedTransfersVisibilityTest` could not run its scenario on MySQL (matched SQLite quoting only). Test-only
  fix in its own commit.

## 11. Files

Commits since `a11ba0e`: `c186eca` correction, `ebd4aa3` historical guidance, `fc5e00c` payment forms, `f51e036`
test portability, `0a608fd` tests, then documentation. Full list: `git diff --name-status a11ba0e HEAD`.
Migrations: `2026_12_05_000001_create_payment_corrections_table`, `2026_12_05_000002_provision_payments_correct_permission`.
The new table is registered in organization backups and both data-reset registries.

## 12. Results

Full tables are in [FINAL_RELEASE_REPORT.md](FINAL_RELEASE_REPORT.md). New tests: 22 correction tests, 1 invoice page
test, 4 frontend tests, `tests/Concurrency/payment_correction_race.php`.

| Required cases | Evidence |
|---|---|
| PC01–PC21, PC23–PC27 | PHP tests (`PaymentCorrectionTest`, `PaymentCorrectionContextTest`) |
| PC22 | Race script scenario B |
| DC01–DC11 | PHP tests; DC02–DC06, DC08, DC09 also in the browser |
| PF01–PF05, PF07–PF09 | PHP and frontend tests, browser |
| PF06 | Existing exchange refund tests, unchanged |
| Phase 02 gaps | Received return, customer-account record, blocked customer, closed payment month, Test Mode HTTP |

The Phase 02 "order with refunds" case is covered indirectly: refunds derive from the order, and payment correction
refuses refunded payments; there is **no dedicated test assigning a customer to an order that has a refund**.

## 13. Browser and PDF evidence

Headless Chrome, temporary profile, synthetic local data. Phase 03 scenarios A–G: **48/48**, no uncaught page errors.
Scenario H: Phase 01 suite **53/53**, Phase 02 suite **38/38**. Driver scripts are temporary and not in the repository.
Run before the last query-scoping change of section 10.

| Evidence | Checked |
|---|---|
| [Receipt](phase-03/A-receipt.pdf) (print-to-PDF) | Method recorded at sale time, order and customer. A receipt is not reissued after a correction |
| [Draft then issued](phase-03/C-invoice.pdf) | Prints VIREMENT |
| [Issued before](phase-03/D-invoice-before.pdf) / [after](phase-03/D-invoice-after.pdf) | Identical extracted text, still ESPÈCES; database row identical |
| [Original](phase-03/E-invoice-v1.pdf) / [new version](phase-03/E-invoice-v2.pdf) | Original name kept with "REMPLACÉE"; V2 names the identified customer |
| [Before/after values](phase-03/before-after.json) | Balances, order, stock |

Screens: [form](phase-03/01-correction-form.png), [preview](phase-03/02-correction-preview.png),
[review notice](phase-03/03-corrected-with-invoice-review.png), [flagged invoice](phase-03/04-issued-invoice-flagged.png),
[journal](phase-03/05-finance-journal.png), [historical order](phase-03/06-historical-order.png),
[order form](phase-03/07-order-payment-blocked.png), [exchange](phase-03/08-exchange-blocked.png),
[restricted](phase-03/09-restricted-role.png), [phone dark](phase-03/10-phone-dark.png),
[Arabic](phase-03/11-tablet-arabic.png).

## 14. Concurrency

MySQL, real processes, no InnoDB deadlock: identical submissions gave one correction; rivals one winner; correction
against reversal exactly one effect; against draft creation the draft ended corrected; against issuance the invoice and
the review list agreed (issuance won every observed round; the other order is covered sequentially by PHP tests).
Rollback after an intermediate failure is covered by a PHP test. Not raced: correction against a refund or a new
payment (both take the same order lock).

## 15. Decisions without explicit product guidance

Original date and receiver kept; today's month must also be open; no `invoices.update_draft` for derived summaries;
hand-written wording rule; reference-only correction allowed; customer-account payments excluded; exchange links
copied; no new historical-document mechanism.
