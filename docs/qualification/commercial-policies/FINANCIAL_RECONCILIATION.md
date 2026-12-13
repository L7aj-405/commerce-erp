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

## Invariants guaranteed by construction
- One paid-amount source: `SalesOrderPaymentCalculator` (posted allocations − refunds). No new financial engine.
- Pending cheques/effets/promises are not allocations, so they never satisfy a deposit.
- Deposit = `Decimal` (bcmath) `total × % / 100`, 4 internal decimals; no float.
- No new payment, allocation, invoice or stock table; no quantity can be invoiced twice (invoice model unchanged).
