# Final Acceptance & CI Report — POS transaction integrity hotfix

Date: 2026-12-01. Production impact: **NONE** (nothing merged, nothing deployed, no production data touched).

| Item | Value |
|---|---|
| Branch | `hotfix/pos-transaction-integrity` |
| Draft PR | [#85](https://github.com/L7aj-405/commerce-erp/pull/85) → `main` (not merged) |
| **Tested code SHA** | `b99be4a62bf1eed43bc3dfc12d05f0d1425c9b4b` |
| Documentation commit | follows the tested SHA and changes only `docs/`; the CI of that commit is verified separately (section 12) |
| Production baseline | `7ecb4a2197a907b5f2832d3970342a206f672880` (0 commits behind) |
| Staging baseline | `80f08e9ca31fec25480d3190df173ef3ad6c8f99` |

Legend: **[CI]** executed by GitHub Actions on the SHA above · **[LOCAL]** executed on this machine on the SHA named · **[PREV]** earlier revision, not accepted as proof · **[NOT VERIFIED]**.

## 1. Required checks on the final code SHA `b99be4a` [CI]

| Check | Run / job | Result |
|---|---|---|
| Full PHP suite, SQLite | [CI run 46746350254](https://github.com/L7aj-405/commerce-erp/actions/runs/46746350254), job 142997054096 | **PASS**, 3172 tests, 25170 assertions, 1 PHPUnit notice (read from the job log) |
| Critical MySQL 8.4 suites | same run, job 142997054178 | **PASS**, 1439 tests, 13004 assertions, 1 notice (read from the job log) |
| **Complete MySQL 8.4 suite** | [Hotfix validation run 46746350280](https://github.com/L7aj-405/commerce-erp/actions/runs/46746350280), job 142997053589 | **PASS**, 3172 test cases, 0 failing (annotation); 1 notice; no skipped test reported; step duration 14 m 12 s. The assertion count was legible only as an image; the JUnit report is a 14-day artifact of the run (not downloaded: authentication needed) |
| MySQL concurrency (real parallel sessions) | CI run, job 142997054148 | **PASS** (includes `customer_assignment_race` and `payment_correction_race`) |
| Frontend: typecheck, tests, production build | CI run, job 142997054304 | **PASS** |
| Architecture guards | inside the SQLite job and the complete MySQL job | **PASS** |
| Pint on changed PHP files (blocking) | job 142997053536 | **PASS** |
| Composer audit | job 142997054433 | **PASS**, no advisory |
| npm audit, production | job 142997054477 | **PASS** |
| **CI gate** | job 143004679878 | **PASS** |
| Pint, whole repository (advisory) | job 142997054011 | FAIL, baseline debt only (section 6) |

Local frontend suite on this SHA: 142 tests; the staging candidate adds 5 staging tests (147).

### Earlier run on `483ed9b` (superseded) [CI]

[Run 46740701020](https://github.com/L7aj-405/commerce-erp/actions/runs/46740701020): everything passed except **npm audit** (job 142976740657, GHSA-37g9-w4hg-h9qr) and therefore the CI gate; the whole-repo Pint advisory also failed. [Run 46740701045](https://github.com/L7aj-405/commerce-erp/actions/runs/46740701045) (complete MySQL): 3172 tests, **1 failure** (section 3). Both were fixed by the two commits below.

## 2. Dependency security

| Advisory | Package | Chain | Fix | Commit |
|---|---|---|---|---|
| GHSA-37g9-w4hg-h9qr (high, published 2026-12-01, memory exhaustion by unbounded pong replies; affects 8.0.0 – 8.22.2) | `ws` 8.22.0 | `laravel-vite-plugin` → `@laravel/multiplex` (optional; installed on Linux and macOS, hence not locally on Windows) → `ink` 7.1.1 → `ws ^8.20.0` | **8.23.0**, the first patched release (published 2026-11-12) | `44aec29` |
| GHSA-pqg4-j6r4-53mv (critical) | `shell-quote` 1.9.0 via `concurrently` | development | 1.12.0 | earlier commit `65b51f1` |
| Vite advisories (high) | `vite` 8.3.2 | development | 8.3.4 with `postcss` 8.5.29 and `nanoid` 3.3.20 | `65b51f1` |

Only lockfile entries changed (version, URL, and the integrity value taken from the registry; the install verified it). `package.json` is unchanged. No `audit fix`, no `--force`. The earlier fixes are preserved (`vite@8.3.4`, `shell-quote@1.12.0` confirmed after `npm ci`). Why the first audit passed: `ws` was vulnerable only from the day the advisory was published, after the earlier fix.

Validated [LOCAL]: `npm ci`, `npm audit --omit=dev` and `npm audit` (0 vulnerabilities), `tsc --noEmit`, frontend tests 142/142, `npm run build`; and a Linux-platform `npm ci` in a scratch copy, where `ws@8.23.0` was installed through the chain above. The CI audit gate was not weakened. The repository has no `typecheck` script; CI runs `npx tsc --noEmit`.

## 3. Complete MySQL failure on `483ed9b`: root cause

One test of 3172 failed: `TenantRedTeam\LifecycleAuditAndSubmissionAttackTest::test_unauthorized_error_response_does_not_disclose_foreign_names_or_debug_details`. A 404 JSON body contained a stack trace (`vendor/laravel`). **Classification: existing baseline test-configuration defect**, not an application regression.

- `phpunit.xml` pins `APP_DEBUG=false`; `phpunit.mysql.xml` did not. CI copies `.env.example` (`APP_DEBUG=true`), so Laravel returned debug output.
- `phpunit.mysql.xml`, the test and `phpunit.xml` are byte-identical on `main`. The existing critical MySQL job never runs the Security suite, so it never showed.
- Locally the same test passed on Windows because the test looks for `vendor/laravel` and JSON-encoded Windows paths use doubled backslashes: a false pass. Production is unaffected (`APP_DEBUG=false` is a deployment requirement).
- Fix `b99be4a`: one line, `<env name="APP_DEBUG" value="false"/>` in `phpunit.mysql.xml`. Test configuration only. The complete MySQL job then passed on `b99be4a`.

The complete-suite job exists only in `.github/workflows/hotfix-validation.yml` (runs for this PR only, ephemeral MySQL container, no secret). It is not part of the permanent CI; decide whether to keep or delete it at merge.

## 4. Staging integration [LOCAL]

| | SHA |
|---|---|
| Staging | `80f08e9ca31fec25480d3190df173ef3ad6c8f99` |
| Hotfix (tested) | `b99be4a62bf1eed43bc3dfc12d05f0d1425c9b4b` |
| **Candidate** (detached local merge, never pushed, no branch) | `b7f1b1e94523aa056077d7c5e6b7e2988a7195ae` |
| Earlier candidate (superseded) | `4ef822e93c7f28720acde537b7e93eab1f04a8c7` |

The merge had no conflict (`routes/web.php` and `translations.ts` merged automatically). The candidate differs from staging only by the hotfix files; staging's Finance register code is untouched, lockfiles equal the hotfix's, and no migration name or timestamp collides.

| Batch (SQLite, all 391 test files, each once) | Tests | Result |
|---|---|---|
| Sales, Payments, POS | 498 | pass |
| Documents, Exchanges, Returns, Contacts, Tenancy, Users | 374 | pass |
| Finance, first half of the files | 315 | pass |
| Finance, second half and subfolders | 336 | pass |
| Inventory, Procurement | 353 | pass |
| Auth, Security, Platform, Policies, Audit, root tests | 393 | pass |
| Settings, Sandbox, MCP | 324 | pass |
| Unit, Catalog | 269 | pass |
| Quotations, FollowUps, Attention, Integrations, Console, Dashboards, Fulfillment, Infrastructure, Notifications, SystemHealth, Timeline, WorkCenter | 346 | pass |
| **Total** | **3208** | **0 failures, 0 errors, 0 skipped** (JUnit totals) |

Also on the candidate: `tsc` 0, frontend 147/147, build 0, Pint on changed files, `npm audit` 0.

**"Finance 315/336" was misread.** Those are the sizes of the two Finance batches (315 and 336 tests), both fully passing: 651 Finance tests, 36 more than the hotfix tree because staging adds the unbilled-register tests. The "one interrupted batch" (b8b) had in fact completed (346/346) before it was stopped, and was rerun in full here. There are therefore **no failing or unaccounted tests: no category A–E item exists.** `phpunit.mysql.xml` is identical on staging, so the APP_DEBUG defect also exists there. [NOT VERIFIED]: MySQL and concurrency on the staging candidate (CI would need a pull request to staging, which was not authorised); the 3208 SQLite figure is local.

## 5. Finance branch conflict plan (read-only preview) [LOCAL]

Branch `fix/fc-03-3-r-financial-integrity` @ `9166489`, not modified. A merge preview with the hotfix conflicts in exactly:

| File | Conflict | Resolution when the Finance work is rebased |
|---|---|---|
| `app/Actions/Documents/CreateFullInvoiceFromSalesOrderAction.php` | Finance replaced the constructor and totals with returns-netting (`InvoiceEligibility`, `InvoiceCoverage`, `netted_returns`); the hotfix replaced the private summary method with `OrderPaymentMethodSummary` | Keep Finance's constructor arguments and netting, add `OrderPaymentMethodSummary`; use `$this->paymentMethods->for($order)`; drop the private method and its two unused imports; the hotfix `representsCurrentOrder` is replaced by Finance's `coverage->representsCurrentOrder` |
| `app/Actions/Documents/IssueInvoiceAction.php` | Both added guards and constructor arguments | Keep **both** guards: Finance's eligibility refusal and stale-draft check, and the hotfix's anonymous-identity rule; both constructor arguments |
| `resources/js/pages/Sales/Orders/Show.tsx` | The props destructuring line | Union of the props (`customerAssignment` and Finance's) |

Afterwards retest both features against Finance's netted-return invoices: drafts built with netting must still receive the customer; payment-correction draft recalculation must not erase `netted_returns`.

## 6. Whole-repository Pint (advisory) [LOCAL + CI]

CI reports 302 files needing formatting on the hotfix. Run locally on a detached copy of `origin/main`: **305 files** on the production baseline. The hotfix has **0 new violations**, none of its changed files appears, and it reduced the list by three files it had to touch (`CompletePosSaleRequest`, `BusinessTimeline`, `TimelinePresenter`). Nothing was reformatted repository-wide; the blocking changed-files Pint gate is intact and passed.

## 7. Historical correction eligibility matrix

Verified by `tests/Feature/Sales/CorrectionEligibilityMatrixTest.php` (13 cases, real domain services, real reconciliation and cleared-cheque records). "Payment" means method, account or reference. Invoice-only correction is refused in **every** state (policy, by design). A new official invoice version exists only through the commercial correction of the Sales Order ("Corriger la commande").

| State | Customer assignment | Payment correction | New official invoice / PDF |
|---|---|---|---|
| Undelivered, no invoice | Supported | Supported | n/a (nothing issued; commercial correction can be opened) |
| Delivered, no invoice | Supported | Supported | n/a; commercial correction refused: a delivered order needs a return/credit-note workflow |
| Undelivered, draft invoice | Supported (draft synchronised, needs `invoices.update_draft`) | Supported (draft method recalculated) | Commercial correction refused until the draft is cancelled |
| Delivered, draft invoice | Supported | Supported | Refused (delivered) |
| Undelivered, issued invoice | **Blocked**: the issued invoice is immutable; use the commercial correction | Supported; the issued invoice is flagged for review, never rewritten | Supported: new version, original superseded with the "REMPLACÉE" watermark |
| **Delivered, issued invoice** | **Blocked** (immutable invoice, no document path) | Supported; invoice flagged | **No supported path**: accounting decision needed (section 8) |
| Closed period | **Blocked** | **Blocked** (original receipt month and today's month) | The correction can still be opened; issuing its new version is refused by the invoice closed-period guard |
| Refunded payment (order not delivered, no issued invoice) | Supported (refund follows the order; money, stock, documents unchanged) | **Blocked** for the refunded payment | Commercial correction can be opened |
| Received return (delivered) | Supported | Supported | Refused (delivered) |
| Customer-account record on the order (credit exception, instalment, promise) | **Blocked** | Supported | Commercial correction can be opened |
| Customer-account payment (advance) | **Blocked** | **Blocked** | Commercial correction can be opened |
| Reconciled payment (expected collection matched) | Supported | **Blocked**: remove the match first | Commercial correction can be opened |
| Cleared cheque / instrument | Blocked: order already identified, replacement unsupported | **Blocked** (instrument lifecycle, customer account) | Commercial correction can be opened |
| Test Mode | Blocked (domain and HTTP) | Blocked (domain and HTTP) | n/a |

Account correction follows the payment column. Returns exist on this baseline only for counter-sale orders (they need the POS warehouse). The commercial correction itself needs `sales_orders.update` and `sales_orders.confirm`, not the new permission.

## 8. Delivered order with an issued invoice: safest proposal (not implemented)

The approved domain has no such path; nothing here bypasses document or fulfilment protection, and no fulfilment, stock or delivered quantity is reopened.

1. **Product/accounting decision first:** is a corrected fiscal document required, or only the customer relationship?
2. **If the relationship is enough** — an append-only `document_identity_links` record (organization, order, invoice, customer, evidence reference, reason, actor, time): set only the `customer_id` relationship columns of the order and the invoice, never the printed snapshot, the PDF or the numbers. Owner-only permission, closed-period guard, preview, audit, idempotency, credit check as in Phase 02, the original anonymous snapshot preserved in the record, and a printable attestation that is explicitly not an invoice. The issued PDF stays byte-identical.
3. **If a corrected document is required** — credit note followed by a new invoice without goods returning. This needs a goods-less credit-note type in the domain, which does not exist today and must be designed with the accountant.

Option 2 is the smallest safe step; it still needs an explicit decision because the issued invoice would carry a different customer link than its printed text.

## 9. Browser and PDF evidence [LOCAL, headless Chrome, synthetic data]

Run on the pre-`b99be4a` code (later commits changed only a lockfile entry and a test configuration): Phase 01 53/53, Phase 02 38/38, Phase 03 **48/48** (after replacing two fixed delays of the test driver by real waits; the first run showed 46/48 because the machine was slow). Screenshots and PDFs: `phase-03/`. No real device, printer or person-operated validation: **[NOT VERIFIED]**.

## 10. Concurrency

CI (MySQL service container): all 19 race scripts pass on `b99be4a`, including customer assignment and payment correction (2 rounds × 4 sessions). Local on `65b51f1`: payment correction race passes, 0 deadlocks.

## 11. Migration, backup, rollback, smoke test

Unchanged from [FINAL_RELEASE_REPORT.md](FINAL_RELEASE_REPORT.md) sections 8–13 (French user guide and production correction procedure included), with these additions found in the repository's own runbook (`docs/release/production-consolidation-01/RUNBOOK.md` on `main`):

1. **Merging to `main` may deploy.** The runbook says Railpack/Coolify runs `migrate --force` at start unless `RAILPACK_SKIP_MIGRATIONS=true`, and requires disabling auto-deploy on the Web and Worker before any merge. The repository also contains a `Dockerfile`/entrypoint (`RUN_MIGRATIONS` off by default). Which one production uses is **[NOT VERIFIED]** — check in Coolify.
2. Checklist: verified database backup and storage backup; quiet period without a month closing; deploy Web, Worker and scheduler on the same revision; `config:clear`, then migrate (3 additive migrations: `2026_12_04_000001`, `2026_12_05_000001` creating `payment_corrections`, `2026_12_05_000002`), `optimize`, `queue:restart`; confirm both permissions are held by Owner only.
3. Rollback: code only; **never `migrate:rollback`** (the `down` of the new table refuses when rows exist); corrections made after deployment stay valid; do not reset an organization's data while old code runs with correction rows present.
4. Open POS sessions: cashiers reload the POS; **Espèces must be selected again** and the account where several exist.
5. Smoke test without creating transactions: login, POS page, a payment page, an order, an invoice; then both diagnostics (`finance:payment-consistency-report`, `sales:customer-consistency-report`, read-only).
6. Historical payments or customers are never repaired automatically; the real affected sale follows the procedure in the release report, after approval.

## 12. Documentation SHA

This report and the two earlier ones are the only change of the documentation commit that follows `b99be4a`. Its CI runs for the same code; its results are reported in the hand-over message and are not claimed here.

## 13. Remaining limitations

- Delivered orders with issued invoices: no customer or document correction (section 8).
- The commercial correction path needs `sales_orders.update`/`confirm`; its credit re-check only on growing totals (existing behaviour).
- Payments of customer accounts, instruments, reconciled or refunded payments are not correctable.
- The Finance customer-settlement and supplier-payment forms still preselect bank transfer (Finance module).
- Arabic strings need a native review; no real-device test; MySQL/concurrency not run on the staging candidate; assertion count of the complete MySQL job is not machine-verified; the whole-repo Pint debt remains.

## 14. Decisions made without explicit product guidance

Replacement keeps the original receipt date and receiver; the current month must also be open; draft invoice summaries are recalculated without `invoices.update_draft`; hand-written draft wording is kept unless it names the removed method; the payment page lists related invoices to anyone with `payments.view` (the Sales Order page already does the same); `ws` pinned to 8.23.0, the first patched release; `APP_DEBUG=false` pinned in the MySQL test configuration; the complete-MySQL gate is a separate workflow limited to this PR; the staging candidate is local and unpushed.

## 15. Final decisions

| # | Decision | Status |
|---|---|---|
| 1 | Functional acceptance | **GO**, conditional on your acceptance of section 13 |
| 2 | GitHub CI acceptance | **GO** for `b99be4a`: every required check, including the complete MySQL suite, is green; the documentation commit's CI is verified separately |
| 3 | Main integration readiness | **CONDITIONAL GO**: technically ready (no conflict, no Finance work included); requires your explicit acceptance of the limitations and auto-deploy disabled first |
| 4 | Staging integration readiness | **CONDITIONAL GO**: clean merge, 3208/3208 SQLite locally; MySQL and CI on the real staging pull request still to run |
| 5 | Production deployment readiness | **NO-GO**: limitations not yet accepted, no person-operated acceptance, deployment settings and backups not verified |

Not authorised and not done: merging PR #85, pushing `main` or `staging`, deploying, correcting any real transaction.
