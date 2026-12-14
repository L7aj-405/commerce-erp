# Financial reconciliation evidence (isolated QA database `ma00_qa`, 2026-12-13)

## Scenario driven through the real actions (no direct SQL writes)
Organization default set from the UI: individuals invoiced after a 40 % deposit (audit `commercial_policy.updated`, reason recorded).

| Step | Order | Paid (posted) | Required | Result |
|---|---|---|---|---|
| S6-a | SO-000003, individual, 5 940.00 MAD | 0.00 | 2 376.00 | Refused: deposit message, source « règle de l'organisation » |
| S6-b | same | 1 000.00 (virement) | 2 376.00 | Refused |
| S6-c | same | 2 400.00 | 2 376.00 | **Issued**, balance 3 540.00 remains receivable |
| S2 | SO-000001, company, 3 432.00 MAD | 0.00 | — (before payment allowed) | **Issued** |

## `php artisan finance:reconcile 1` (read-only), after the scenario
| Check | Result |
|---|---|
| R-1 receivables + unbilled = remaining on confirmed orders | PASS: expected 50 418.0000 = actual 50 418.0000; receivable 6 972.0000 = 3 540 + 3 432 |
| R-2 account balances | SKIPPED: no opening position on the QA accounts (not a pass) |
| R-3 monthly collected = Σ allocations + advances − refunds | PASS (12 months) |
| R-4 monthly invoiced = invoices − credit notes | PASS |
| R-5 payments = Σ allocations (+ advances); no negative order balance | PASS — the deposit is counted once |
| R-6 issued documents match snapshots | PASS (2 documents) |
| R-7 stock = Σ movements | PASS |
| R-8..R-10 supplier side | PASS (no supplier data) |

Other read-only reports: `finance:payment-consistency-report` and `sales:customer-consistency-report` found no inconsistency.
`inventory:reconcile-reserved-balances --organization=1`: 13 balances, 0 discrepancies. `inventory:transit-hold-report`: nothing to process.

## CP-07 dataset (`ma00_qa`, after the CP-03..06 migrations; log in `evidence/cp07_dataset.log`)
Driven through the real actions: Policy Center sections (partial BL, partial + consolidated invoicing), account opening
position 50 000, customer opening balance 1 200, orders SO-000018 (10 × 1 000 HT) and SO-000019 (5 × 1 000 HT, −10 %),
BL 4 + 6 + 5, partial invoice 3/2026 (4 800) and consolidated 4/2026 (12 600), advance 3 000 assigned to 3/2026, transfer
2 000 on SO-000019, cheque 1 500 in portfolio, returns (2 units resalable on 3/2026 → credit 2 400; 1 unit quarantine on
4/2026 → credit 1 080, written off at inspection), supplier invoice 6 000 approved, rent obligation 4 000 paid.
Refused as expected: BL1 invoiced twice, advance over-allocation, 3rd unit returned on 3/2026, back-office exchange.

| Invoice | Total | Credited | Settled | Outstanding |
|---|---|---|---|---|
| 3/2026 partial | 4 800 | 2 400 | 2 400 | 0 |
| 4/2026 consolidated | 12 600 | 1 080 | 2 600 | 8 920 |

Debt counted once: customer receivable 8 920 = SO-000018 remaining 6 600 (12 000 − 2 400 − 3 000) + SO-000019 remaining
2 320 (5 400 − 1 080 − 2 000); cash on the two payments exactly 5 000; unbilled 0.

`finance:reconcile 1`: **R-1..R-10 PASS** (R-1 expected = actual 59 338; R-2 PASS on the account with an opening position,
the EUR account has no opening and no movement; R-6 7 documents; R-8..R-10 1 supplier invoice). `invoices:source-report`: clean.

## Invariants guaranteed by construction
- One paid-amount source: `SalesOrderPaymentCalculator` (posted allocations − refunds). No new financial engine.
- Pending cheques/effets/promises are not allocations, so they never satisfy a deposit.
- Deposit = `Decimal` (bcmath) `total × % / 100`, 4 internal decimals; no float.
- No new payment, allocation or invoice engine: partial / consolidated invoices are `invoices` rows; `invoice_line_sources`
  bounds what is invoiced per order line (delivered − returned − (invoiced − credited)), re-checked under lock at issue.
- `invoice_settlements` never creates money: per (payment, order) it is ≤ the net allocation; per (invoice, order) ≤ the
  invoice part − its credit notes. Receivables use `sourcedDueByOrderQuery` so a consolidated invoice is never added on top
  of its orders' remainders.
