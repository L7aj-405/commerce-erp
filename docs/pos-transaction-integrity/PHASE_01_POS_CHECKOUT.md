# Phase 01 — POS Checkout Integrity

Date: 2026-12-01. Branch: `hotfix/pos-transaction-integrity`. Local only: not pushed, not merged, not deployed.

## 1. Executive summary

Both confirmed defects are fixed and covered by tests.

- A new POS payment no longer defaults to Espèces. The cashier must choose the method.
- Going to checkout without a customer now asks to select one, create one, or continue as Client comptoir.

Validation: 3106 of 3107 PHP tests pass on SQLite; the one failure is a date-dependent Finance test that also
fails without this change (section 13). POS, Payments and Documents pass on MySQL 8.4 (461/461). Frontend tests,
type check and build pass. 53/53 scripted checks pass in a real headless Chrome.

## 2. Initial Git and workspace status

- Main workspace: branch `fix/fc-03-3-r-financial-integrity` at `9166489`, in sync with its remote, with
  untracked folders and files under `docs/` (`finance/fc-03.2/staging-uat`, `phase-1-foundation`,
  `product-audit`, `sprint-1`). No modified tracked files.
- One older stash (`local-work-before-migration-hotfix`) and several other worktrees existed.
- This campaign used a new worktree, `../wt/pos-hotfix`, created from `origin/main`.

## 3. Baseline SHAs (after `git fetch origin`)

| Ref | SHA |
|---|---|
| `origin/main` | `7ecb4a2197a907b5f2832d3970342a206f672880` |
| `origin/staging` | `80f08e9ca31fec25480d3190df173ef3ad6c8f99` |

Staging is 3 commits ahead of and 5 behind main (FC-03.2 unbilled sales register). The POS pages, POS actions,
document actions and POS tests are identical on both; they differ in two Finance controllers and `routes/web.php`.

Baseline before editing: type check clean, frontend 114/114, `tests/Feature/Pos` plus the invoice payment method
test 210/210.

## 4. Confirmed root causes

1. Both layouts ran `onCheckout={() => setPanelMode('checkout')}` with no customer check.
2. `buildInitialPayment()` preselected `cash`, a cash account, and the total as cash received. Full settlement used it.
3. `submitReview()` dropped rows without a method or a positive amount, so an incomplete row vanished silently.
4. Found while tracing: with several compatible accounts, the first by name was preselected, so money could be
   attributed to an account nobody chose. The review payload also fell back to the first compatible account.

The backend was **not** at fault: `CompletePosSaleRequest` already required a valid method, account and amount, and
no server path falls back to cash.

## 5. Implementation decisions

- Payment and guard rules are pure modules (`pos-shared.ts`, `paymentValidation.ts`, `checkoutGuard.ts`).
- A receipt account is filled in only when it is the **sole** compatible one. With several, the cashier chooses. A
  switch of method keeps an account only if the cashier picked it and it stays compatible (`accountTouched`).
- One guard serves desktop and mobile. It also runs at "Vérifier la commande", because a customer can be removed
  inside the checkout panel.
- The payment snapshot store is kept. It now forgets only the completed or deleted draft, not every draft, so a held
  sale keeps its selection after another sale completes.
- Re-clicking the current settlement mode no longer resets the payment rows.

## 6. Files changed

| File | Change |
|---|---|
| `resources/js/pages/Pos/Index.tsx` | Shared checkout guard, dialog wiring, per-draft snapshot cleanup |
| `resources/js/pages/Pos/PosCheckoutPanel.tsx` | Explicit validation, field highlighting, no account fallback |
| `resources/js/pages/Pos/pos-shared.ts` | No default method; account, assignment and total-tracking rules |
| `resources/js/pages/Pos/paymentStore.ts` | Snapshot version 2, legacy migration, per-draft removal |
| `resources/js/pages/Pos/paymentValidation.ts` (new) | Row and settlement validation |
| `resources/js/pages/Pos/checkoutGuard.ts` (new) | Guard rules |
| `resources/js/pages/Pos/useCustomerCheckoutGuard.ts` (new) | Guard state |
| `resources/js/pages/Pos/PosCustomerPrompt.tsx` (new) | Identification dialog |
| `resources/js/i18n/translations.ts` | French and Arabic strings; placeholder "Modalité de paiement" |
| `app/Http/Requests/Pos/CompletePosSaleRequest.php` | French message for a missing or invalid method (Pint also tidied one import) |
| `tests/Feature/Pos/PosCheckoutIntegrityTest.php` (new) | 15 tests |
| `tests/Frontend/pos-checkout-integrity.test.ts` and 2 support files (new) | 20 tests |

No migration, route, permission or dependency change.

## 7. Before and after

| Situation | Before | After |
|---|---|---|
| New full payment | Espèces, a cash account, tender = total | Amount only; placeholder "Modalité de paiement" |
| Review without a method | Went through as cash | Blocked: "Veuillez sélectionner une modalité de paiement." |
| Amount without a method on a split row | Silently dropped | Blocked and highlighted |
| Method without an amount | Silently dropped | Blocked and highlighted |
| Several compatible accounts | First one preselected | Cashier selects |
| Checkout without a customer | Straight to payment | Identification dialog |
| Deferred sale | No payment | Unchanged |

## 8. Customer identification workflow

"Client comptoir" is **not a customer record**. It is a draft with no `customer_id` (`customer: null`). Names are
never compared, so a real record named "Client comptoir" counts as an identified customer.

1. "Passer au paiement" with a customer: checkout opens, no dialog. Ignored while a customer is being attached or removed.
2. Without a customer: **Aucun client sélectionné** with *Sélectionner un client*, *Créer un client* (only with
   `customers.create`) and *Continuer avec Client comptoir*.
3. Select or create uses the existing `PosCustomerDialog`. Checkout resumes only when the same draft really holds that
   customer. On a failed attachment the existing error shows, the draft is unchanged, and a newly created customer
   stays searchable in the dialog, so a retry attaches it instead of creating another.
4. Walk-in: acknowledged for that draft only. It is dropped on a new, held, resumed or completed sale, a draft
   change, a customer attachment or an emptied cart. A page reload asks again.
5. Closing the dialog stays where the cashier was and changes nothing.

The second click of a double click on the walk-in button is ignored, so a double tap cannot skip the question.

## 9. Payment initialization workflow

- Full: one row with the total, no method, account, tender or reference. The untouched amount follows the total.
- Partial: one empty row. Deferred: no rows; no method or account required; no `Payment` created.
- Choosing Espèces fills the tender with the amount; change and insufficient-tender rules are unchanged.
- Choosing another method clears cash-only data.
- Only a completely empty row (no method, amount, reference or account) is ignored.

Method labels are the existing ones (Espèces, TPE / Carte, Virement, Chèque). They were not renamed to
"Carte bancaire / TPE" or "Virement bancaire", to keep POS, receipts and Finance consistent.

## 10. Backend validation

Path traced: `POST /pos/sales` → `PosController::complete` (permissions) → `CompletePosSaleRequest` →
`CreatePosSaleAction` (one transaction: stock guard, confirmation, `RecordSalesOrderPaymentsAction` →
`RecordPaymentAction`, fulfilment). `RecordPaymentAction` checks organization, active status, currency, method
compatibility, remaining amount, business date and closed period.

Rules are unchanged. Only the message for `payments.*.method` was added. New tests prove that a missing, null, empty
or unknown method, a missing account or amount, an inactive account or another organization's account leave the
draft, payments, reservations, movements and balances untouched. Financial accounts belong to the organization, not
to a store, so there is no per-store account restriction to enforce.

The invoice method summary is still derived from posted payments. Verified: bank transfer gives `VIREMENT`; a
deferred sale gives none. The official PDF renders that same column; the PDF itself was not opened in this phase.

## 11. Legacy payment snapshot strategy

Snapshots now carry `version: 2`. An unversioned snapshot (written by the previous release) is migrated:

| Kept | Dropped |
|---|---|
| Settlement mode, amounts, amount-edited flag, references, non-cash methods | Cash method, cash received, receipt account (re-filled only if it is the sole compatible one) |

Every legacy cash selection is cleared, including ones that may have been explicit (partial mode), because the old
format records no provenance. An unknown version or damaged value is ignored.

**Effect on open POS sessions** once the release is loaded: a cashier with an open cart that showed Espèces must
select it again; where several accounts accept a non-cash method, the account must be chosen again. Posted payments
are not touched.

## 12. Authorization and security

- Customer creation: the button follows `customers.create`, and the endpoint refuses without it (tested).
- Account list and payment recording keep the existing organization scoping, `payments.create` and store membership.
- Transactions, row locks, idempotency, closed-period guard and Test Mode code paths are unchanged.
- No production or staging system was contacted. All data was synthetic, on local databases.

## 13. Automated test results

| Command (from the worktree) | Result |
|---|---|
| `php vendor/bin/phpunit tests/Feature/Pos/PosCheckoutIntegrityTest.php` | 15/15 |
| `php -d memory_limit=2G vendor/bin/phpunit` (SQLite, full) | **3106/3107, 1 failed** |
| `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/Pos tests/Feature/Payments tests/Feature/Documents` | 461/461 (MySQL 8.4.3) |
| `npm run test:frontend` | 134/134 |
| `npx tsc --noEmit -p .` | clean |
| `npm run build` | success |
| `vendor/bin/pint --test` on the two changed PHP files | pass |
| `git diff --check` | clean |

The failure: `CustomerCollectionsCreditInstrumentsTest::test_receivables_sections_aging_reminders_and_export_over_http`.
It was re-run with the only changed PHP source restored to `origin/main` and failed the same way. It depends on the
calendar (fails from the 1st to the 10th of a month). A test-only fix exists as `9166489` on
`fix/fc-03-3-r-financial-integrity`; it was **not** brought here because it belongs to the Finance campaign.

**Not verified:** full MySQL suite, MySQL concurrency scripts (no money or stock write path changed), `composer audit`,
`npm audit`, whole-repository Pint, GitHub CI (branch not pushed). No separate lint tool is configured.

Where each requested case is covered (F = frontend rules, P = PHP, B = browser, E = existing PHP suites):

| Cases | Evidence |
|---|---|
| C01–C04 | F, B (C03 also P) |
| C05, C09 | P, B |
| C06, C07, C11 | F or P, B |
| C08 | F (resume rule), P (refused attachment). The failed-attach dialog was **not** exercised in the browser |
| C10 | B (desktop, phone, tablet) |
| C12 | P |
| P01–P05, P12–P16 | F; P03, P12 also B |
| P06, P07 | P |
| P08–P11 | F, B (persisted rows), E |
| P17–P21 | F, B |
| R01–R05, R09–R11 | E (idempotency, atomicity, totals, fulfilment, tenancy), plus P rollback assertions |
| R06 | P |
| R07, R08 | P checks the payment, its account and the order status; balance calculations are covered by E |
| R12 | No document code changed; E |

## 14. Local end-to-end evidence

Headless Chrome with a temporary profile, driven over the DevTools protocol, against `artisan serve` and a dedicated
local database seeded with `LocalVerificationSeeder` plus five receipt accounts (two of them banks). Final run on a
fresh database: **53/53 checks, no uncaught page errors.** The driver script was a temporary file and is not in the
repository.

| Scenario | Result |
|---|---|
| 1. Existing customer, bank transfer | Pass; stored `bank_transfer` on the chosen bank |
| 2. Create customer from the warning, complete | Pass; double click created one customer; paid by card |
| 3. Continue as Client comptoir | Pass; no customer record, `customer_id` NULL |
| 4. No payment method | Pass; blocked, field marked invalid |
| 5. Espèces, tender and change | Pass; payment stores the amount due (1428), tender 2000, change 572 on screen |
| 6. Deferred sale | Pass; no payment row |
| 7. Return to cart and reopen | Pass; also layout change and reload |
| 8. Next sale | Pass; unselected |

Also: cheque, legacy snapshot, held sale resume, phone in dark mode, tablet in Arabic right-to-left.

Screenshots in [`screenshots/`](screenshots/): [warning](screenshots/01-customer-warning.png),
[method required](screenshots/02-method-required.png), [bank transfer](screenshots/03-bank-transfer-review.png),
[walk-in cash](screenshots/04-walk-in-cash-review.png), [deferred](screenshots/05-deferred-review.png),
[phone dark](screenshots/06-mobile-dark-warning.png), [Arabic tablet](screenshots/07-tablet-arabic-warning.png).

Not done: testing by a person, physical touch devices, screen readers, receipt printing, Firefox or Safari.

## 15. Known limitations and risks

1. **Cash is still the default outside the POS:** `resources/js/pages/Sales/Orders/Show.tsx` (record payment) and
   `resources/js/pages/Sales/Exchanges/Show.tsx` (exchange settlement). Both are outside this phase; recommended next.
2. The printed receipt does not show cash received or change. This predates this work.
3. An invoice draft still allows a free-text payment method summary that can differ from the payments (Phase 02/03).
4. The date-dependent Finance test will turn CI red for a pull request run in the first ten days of a month.
5. With two or more accounts for a method, the cashier now makes one extra selection on every such payment.
6. The guard dialog's wiring is verified by the browser run only; the repository has no interactive component tests.

## 16. Decisions made without explicit product guidance

- No automatic account when several are compatible.
- Guard repeated at review after a customer is removed inside checkout.
- Walk-in acknowledgement is not kept across a page reload, and is dropped when the cart is emptied.
- All legacy cash snapshots require reconfirmation.
- Snapshots of other drafts survive a completed sale.
- Existing method labels kept; Arabic strings added for the new messages (to be reviewed by an Arabic speaker).
- Method and walk-in wording elsewhere ("Vente au comptoir" on the customer card) left as is.

## 17. Branch and commit

`hotfix/pos-transaction-integrity`, implementation commit `7e202dc82abaf85e578631898826089e49a7e382`
("fix(pos): require explicit payment method and guard anonymous checkout"), followed by the commit adding this report.

## 18. Finance work

Preserved. Nothing was stashed, reset, merged or edited in the main workspace or other worktrees; `main` and
`staging` were not changed. The local MySQL server was started for testing. The test database
`commerce_erp_dev_test` (wiped by design on every run) was used.

## 19. Recommendation for Phase 02

**GO**, subject to your approval and review of this phase. Before release: decide how to handle the Finance test date
issue on this branch, run GitHub CI, and have a cashier try the new flow.
