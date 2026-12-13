# CP-01 → CP-07 — Final acceptance (branch `feat/ma-00-erp-stabilisation`)

## Status per item
| Item | Status | Notes |
|---|---|---|
| CP-00 discovery | Done | CURRENT_COVERAGE.md |
| CP-01 policy center + resolver + inheritance + history | **Done** | `/settings/commercial-policies`, 8 sections; one writer per setting; audit `commercial_policy.updated` |
| CP-02 payment requirement (full / deposit / none), timing, terms, messages | **Done** | enforced server-side; misleading full-payment text corrected; tolerance field labelled informational |
| CP-03 partial / multiple BL | **Not implemented — blocker** | MIGRATION_PLAN.md; section shows the current full-BL rule, no fake control |
| CP-04 partial / consolidated invoices | **Not implemented — blocker** | invoice family per order; invoice-source design documented |
| CP-05 invoice-level allocations, cheques / LCN | **Not implemented — blocker** | allocation ledger keyed by order |
| CP-06 returns / credit notes on partial invoices, exchanges | **Unchanged — depends on CP-04** | existing returns/credit notes untouched |
| CP-07 integration, legacy transit report, migration safety, scenarios, reconciliation | **Done** | `inventory:transit-hold-report` (read-only); FINANCIAL_RECONCILIATION.md |

## Safeguards
No new financial engine, ledger, payment table or invoice table. Additive nullable column only. Permissions unchanged
(saving requires `settings.billing.manage`; viewing requires the settings permissions; customer overrides keep
`finance.customers.terms.manage`). Tenant-scoped (active organization only; sandbox → 404). Issued documents never
recalculated (tested). bcmath decimals only. Pending instruments never count as paid.
No claim of Moroccan legal/tax compliance is made: the payment rule is commercial, not a legal invoicing obligation.

## Verification
See the delivery report in the commit history / PR description for the exact commands and results.
Browser (local QA, 127.0.0.1:8140): FR light and AR RTL dark verified on the center and the customer terms form; save → audit row verified.
Mobile viewport: not verified (window resize unavailable in the browser tool).

## Decision
**GO for staging UAT of CP-01/CP-02/CP-07** after green GitHub CI (SQLite + full MySQL allowlist) and the staging migrations.
**NO-GO for claiming CP-03..CP-06**: they need the documented data-model work.
