# Batch 01 (UX-R04/R05/R06) — final acceptance

## Status: not yet ready for approval

Financial reconciliation and capability preservation have test evidence. Visual readability is **not** fully demonstrated: the latest
layout of the Situation and Suivi tabs has no screenshot (see `BROWSER_VALIDATION.md`).

Documents: `FINANCIAL_RECONCILIATION.md`, `CAPABILITY_PRESERVATION.md`, `VISUAL_REFINEMENT.md`, `BROWSER_VALIDATION.md`, `screenshots/`.

## Financial scenarios

**B** seen in the browser on QA data · **T** automated test (SQLite) · **S** source only.

| Scenario | Evidence | Where |
|---|---|---|
| Return before invoicing | T | `Sales/Remediation` suites |
| Return after invoicing, issued credit note | T | `RefundObligationTest`, `CustomerBalanceNoCrossOrderNettingTest` |
| Refund obligation | T | `RefundObligationTest` |
| Debt plus refund obligation, never netted | T | `RefundObligationTest`, `CustomerBalanceNoCrossOrderNettingTest` |
| Debt plus unallocated advance | B, T | QA data; no-netting suite |
| Rejected and cleared instruments | T | `CustomerCollectionsCreditInstrumentsTest` |
| Reversed payment | T | no-netting suite, `RefundObligationTest` |
| Opening balance | B (Accueil line), T | `FinanceHomeWorkspaceTest`, `CustomerAccountsPhase2Test` |
| Fully prepaid unbilled order | B, T | QA data; `FinanceHomeWorkspaceTest` |
| Mixed-currency customer | B, T | `MultiCurrencyAccessTest` |
| Restricted permissions | T | `FinanceClientsPhase3SecurityTest`, `MultiCurrencyAccessTest` |
| Cross-store and cross-organization isolation | T | `RefundObligationTest`, no-netting and security suites |

## Regression (final tree)

| Check | Result |
|---|---|
| `tsc --noEmit` | clean |
| Frontend tests | 167 passed |
| `npm run build` | succeeded |
| Pint on PHP files changed against staging | passed |
| 13 affected PHP test files | 97 passed, 812 assertions |
| Acceptance-scenario suites (before the last Accueil and Situation edits) | 161 passed |
| Full Finance folder (earlier tree, before the multi-currency status fix) | 723 passed |

Local PHP tests use SQLite and prove nothing about MySQL; MySQL evidence is the CI run on this branch.

## Unresolved limitations and open decisions

- Screenshots and browser review of the redesigned Situation and Suivi tabs.
- The multi-currency account still lists zero rows in each currency block.
- Balance âgée, the statement and schedules scroll sideways on phones.
- Keyboard users pass 25 stops before page content (application shell).
- Manual reminders exclude multi-currency customers.
- The Relances list is organization-wide, so the promise count under a store filter can differ from the list.
- Promises without an order have no store: should they be attributable to one?
- Should opening-balance debt join the aging buckets? Today it is shown apart.
- No real device, Safari/Firefox, screen-reader or measured-contrast check.
