# UAT-FIX-03 — Financial integrity and commercial workflow corrections

Source: staging UAT Round 03, organization "10xScale QA Morocco". Branch `fix/uat-03-financial-integrity`, based on
`origin/staging` 02680e1. Only the titles of the Round 03 findings were available to the implementation; FIX-04 to FIX-11
were investigated from the code. A finding is **code-confirmed** when a reproducible defect exists in the code with a
regression test; its **staging root cause** stays unverified until the read-only diagnostic has run on staging.

## Findings

| ID | Correction | Code-confirmed | Staging root cause |
|---|---|---|---|
| FIX-01 | Deposit threshold rounded half-up once to the currency precision, displayed = enforced | yes | pending diagnostic (SO-000046) |
| FIX-02 | Refunds executed in currency minor units against one boundary (`ReturnRefundBoundary`); half-unit residue shown as a rounding difference | yes | pending diagnostic (RET-00021 / PAY-000043) |
| FIX-03 | Anonymous orders shown as "Commandes sans client" in the aged balance, dashboard and exports; grand totals reconcile | yes | pending diagnostic (2 000 MAD gap) |
| FIX-04 | Coverage ignores released or missing reservations | yes | pending diagnostic (SO-000007) |
| FIX-05 | Partial hand-over units counted back in allocation counters; POS addenda shown as handed over | yes | pending diagnostic (SO-000054) |
| FIX-06 | Refund confirmation, new operation id per refund (returns and exchanges) | yes | — |
| FIX-07 | Instruments (LCN / cheques) recorded only on accounts accepting their settlement method | yes | legacy accounts may need the method ticked (data) |
| FIX-08 | Invoice timing refusals shown as translated data; partial invoice disabled when it would be refused | yes | — |
| FIX-09 | Return / quarantine UX: errors shown, held state, translated labels, permissions | yes | — |
| FIX-10 | Credit warnings visible; monitoring uses the check's advance rule | yes | — |
| FIX-11 | Arabic terminology, flash messages, hard-coded labels | yes | human translator review recommended |

## Closure decisions (approved by the project owner)

- **Refund obligations**: every report (refunds dashboard and rows, customer-finance to-do, monthly situation, Excel / PDF /
  accountant workbook) splits the obligation into the refundable amount and the sub-minor-unit rounding difference, with
  the same boundary as the refund itself. refundable + rounding difference = the existing obligation: reconciliation
  identities are unchanged; nothing is written off or posted.
- **POS credit control**: judged on the exposure left after the checkout's verified tenders (cash, card, transfer; never a
  cheque). The review step shows the same decision (read-only preview); the checkout re-evaluates under the customer lock.
- **Exchange refunds**: the requirement is the executable amount; `ExchangeSettlement::requirement()` adds a
  `rounding_difference` key (all consumers read the result by key).

## Validation

Executed by the project owner on Windows (local, SQLite + MySQL suites as instructed); agents executed no suites.

| Run | First result | Correction | After correction |
|---|---|---|---|
| TEST-01 (Round 03 + closure tests) | 43 tests, 4 failed | 4c08260: `invoiceOverpaymentAsOf()` rounded at 4 decimals (SQLite float noise); fixtures (whole-unit cart quantity, unreachable overpayment state) | reported passing |
| TEST-02 | 34 tests, 1 failed | befe91f: counters test enables returns through the settings workflow | reported passing |
| Sales, Payments, Policies regression | 515 tests, 11 failed | 9a8b16c: settlement matrix asserts the full named contract incl. `rounding_difference` | reported passing |
| Complete local regression | — | — | reported successful by the project owner (2026-12-25) |

**Known local failure, pending Linux CI verification**: `tests/Feature/Finance/SupplierInvoiceAttachmentTest.php` fails on
the Windows workstation. It is not touched by this branch and is treated as environment-specific until the Linux CI run
confirms it.

CI for the pull request: complete PHP suite, MySQL 8.4 critical suites, MySQL 8.4 concurrency, frontend, Pint (changed files
and baseline), composer / npm audit, architecture guards and the complete MySQL 8.4 suite (`hotfix-validation.yml`, this
branch added to its allowlist).

## Remaining limitations (owner decisions, not defects of this branch)

- A financially **blocked** customer stays warned / refused at the POS even when paying in full (restriction kept).
- Exchange **payments** (customer pays the difference) do not use the currency-precision boundary.
- Cancelled customer instruments keep their number (unique index `cust_instr_number_uq`).
- The return "delivered" figure counts a fully shipped order as delivered while goods may still be with the carrier.
- Some server-side refusals are French only; Arabic "client" terminology (عميل / زبون) still mixed in older keys.
- Excluding released reservations from coverage may turn lines from "covered" to "shortage" on existing orders (correct, but visible).

## Staging diagnostic

`docs/finance/uat-03/staging-diagnostic.php` (+ `diagnostic-fix04-05.php`, `diagnostic-fix07-10.php`, same folder):
MySQL `SET SESSION TRANSACTION READ ONLY`, one transaction always rolled back, every query filtered on the single
organization resolved by exact name, contact columns removed, two-step target verification (`--verify-target`, then
`--expect-host` / `--expect-db` / `--expect-org-id`; APP_ENV is not accepted as proof). No write call exists in the three files.
