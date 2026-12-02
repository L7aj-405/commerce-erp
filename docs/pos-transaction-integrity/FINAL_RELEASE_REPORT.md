# POS Checkout Integrity & Secure Corrections — Final Release Report

Date: 2026-12-01. Branch `hotfix/pos-transaction-integrity`. **Not merged, not deployed. Production impact: none.**

> Superseded for CI status, dependency findings, MySQL results and release decisions by [FINAL_ACCEPTANCE_CI_REPORT.md](FINAL_ACCEPTANCE_CI_REPORT.md). Sections 8 to 13 (deployment, rollback, user guide, production procedure) remain valid.

## 1. Decisions

| Question | Decision |
|---|---|
| Functional acceptance | **Conditional GO**: delivered behaviour works in tests and scripted browser runs; delivered-order document correction is deliberately not provided; needs a person's acceptance |
| Push the isolated branch for CI | **GO** (recommended next step, on your approval) |
| Integrate into `main` and `staging` | **NO-GO** until section 3 is complete and CI is green |
| Production deployment | **NO-GO** |

## 2. Content of the three phases

| Phase | Delivered |
|---|---|
| 01 | Customer question before checkout; no default payment method or ambiguous account at the POS; incomplete rows refused |
| 02 | Identify the customer of a confirmed counter sale from the order or invoice draft; permission, audit, safeguards |
| 03 | Payment method/account/reference correction; explicit method on the two other sales payment forms; diagnostics; guidance for historical documents |

Reports: [Phase 01](PHASE_01_POS_CHECKOUT.md), [Phase 02](PHASE_02_CUSTOMER_INVOICE_INTEGRITY.md),
[Phase 03](PHASE_03_SECURE_CORRECTIONS.md). The Phase 02 "MySQL not verified" statement is superseded below.

## 3. Mandatory validation still incomplete

1. **Full SQLite suite not run on the Phase 03 code.** Last full run: Phase 02, 3125/3125. In Phase 03 only targeted
   SQLite runs were made (Unit with Payments 298/298; the correction and assignment tests).
2. **Payment correction race not re-run after the last query change.** It passed (3 rounds × 4 sessions) before a change
   that added `organization_id` filters to eligibility queries. The re-run was stopped by the tool host: memory was
   critically low. It was not restarted.
3. **MySQL batches b2, b3, b4, b6 and b7 ran before that same change** (two files: the eligibility service and the
   payment report). Batches b1, b5, b8a and b8b ran after it, including the correction tests and architecture guards.
4. **GitHub CI has never run on this branch.**
5. No test by a person, on a physical device or printer, or in a browser other than headless Chrome.
6. The merged `staging` result has not been tested.

## 4. MySQL 8.4.3 results (local, `phpunit.mysql.xml`, database `commerce_erp_dev_test`)

Command per batch: `php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml --no-progress <paths>`.
The batches list each of the 385 test files exactly once (checked by script).

| Batch | Paths (under `tests/`) | Tests | Result |
|---|---|---|---|
| b1 | Feature/Sales, Payments, Pos | 474 | pass |
| b2 | Feature/Documents, Exchanges, Returns, Contacts, Tenancy, UsersRolesPermissions | 374 | pass |
| b3 | Feature/Finance, first half of the files | 304 | pass |
| b4 | Feature/Finance, second half and subfolders | 311 | pass |
| b5 | Feature/Inventory, Procurement | 353 | pass (first run 352: test portability defect, fixed) |
| b6 | Feature/Auth, Security, Platform, Policies, Audit, three root tests | 393 | pass |
| b7 | Feature/Settings, Sandbox, Mcp | 324 | pass |
| b8a | Unit, Feature/Catalog | 269 | pass (first run 268: new unscoped queries, fixed) |
| b8b | Quotations, FollowUps, Attention, Integrations, Console, Dashboards, Fulfillment, Infrastructure, Notifications, SystemHealth, Timeline, WorkCenter | 346 | pass |
| **Total** | | **3148** | **0 failures, 0 skipped** (final run of each batch) |

## 5. Other validation

| Check | Result |
|---|---|
| Other CI race scripts (18: 17 earlier ones and customer identification) | all pass |
| Payment correction race | pass before the last change; re-run not completed |
| Frontend tests | 142/142 |
| `tsc --noEmit`, production build | pass |
| Pint on every PHP file changed against `main`; `git diff --check` | pass |
| `composer audit --locked` | no advisory |
| `npm audit --omit=dev` | 0 vulnerabilities |
| `npm audit` (with development tools) | 3: `shell-quote` critical (via `concurrently`), `vite` high; lockfile unchanged from `main`, not upgraded |
| Browser: Phase 01 / 02 / 03 | 53/53, 38/38, 48/48 |

The Finance date fix (`cc625bb`) changes one test file only.

## 6. Campaign diff and Finance isolation

Against `origin/main` `7ecb4a2` (unchanged): 0 commits behind, no merge conflict. No commit of the Finance branch is
an ancestor of this one. The Finance workspace, branch, stash and untracked files were not modified.

## 7. Integration strategy (prepared, not executed)

| Target | Preview | Steps |
|---|---|---|
| `main` | Clean | Pull request from the hotfix; require the full CI gate; merge commit, history preserved |
| `staging` (`80f08e9`) | Clean three-way merge preview; overlapping files `translations.ts`, `routes/web.php` | Separate branch from `staging`, merge the hotfix, review that diff, run CI, pull request |
| Unfinished Finance branch `fix/fc-03-3-r-financial-integrity` | **Conflicts** in `CreateFullInvoiceFromSalesOrderAction`, `IssueInvoiceAction`, `Sales/Orders/Show.tsx` | Resolve when that work rebases on the integrated `staging` |

Never merge `staging` into `main`. The Finance work changes invoice netting and returns and has migrations dated
2026-12-04 and 2026-12-05 (different names): **payment correction and customer identification must be retested against
it** before it is released.

CI runs on pull requests and pushes to `main`/`staging`, or manually. A bare branch push runs nothing: start the
workflow with *Run workflow* on the branch, or open a draft pull request.

## 8. Database changes

| Migration | Effect | Safety |
|---|---|---|
| `2026_12_04_000001` | Permission `sales_orders.assign_customer`, Owner | Additive, idempotent |
| `2026_12_05_000001` | New table `payment_corrections` | Additive; no existing row read or changed; `down` refuses if rows exist |
| `2026_12_05_000002` | Permission `payments.correct`, Owner | Additive, idempotent |

No dependency change.

## 9. Deployment checklist

1. CI green on the exact commit to deploy.
2. Take and **verify** a database snapshot (`DEPLOYMENT_CHECKLIST.md` section 9) and an organization backup.
3. Pick a quiet time; avoid a month-closing operation.
4. Deploy the same image to web, worker and scheduler.
5. `php artisan config:clear` (the permission migrations refuse a stale cache), `php artisan migrate --force`,
   `php artisan optimize`, `php artisan queue:restart`.
6. Confirm both permissions exist and are held by Owner; grant them to other roles only deliberately.
7. Ask cashiers to reload the POS. Open carts: **Espèces must be selected again**, and the account where several exist.
8. Smoke test without creating test transactions: open the POS, a payment page, an order, an invoice.
9. Run both diagnostic commands and keep their output.

Web and worker must run the same version: workers load the same models, audit events and table list for backups.

## 10. Rollback plan

- Roll back **code only**. Keep the migrations: **never run `migrate:rollback`**. Run `optimize:clear`, `queue:restart`.
- Corrections made after deployment remain valid: they are ordinary reversed and posted payments, so balances and
  reports stay correct with the old code. The link table is simply ignored; invoices keep their current text.
- Customer identifications remain valid ordinary relationships.
- While the old code runs with correction rows present: an organization **data reset would fail** on the foreign key
  (nothing is deleted), and **organization backups would omit the correction links**. Do not reset, and rely on database
  snapshots, until the new code is restored. A backup made by the new code contains a table the old code does not know.
- Version 2 payment snapshots in browsers are readable by the old POS.
- Restoring the pre-deployment database snapshot **erases** every transaction and correction made since: last resort.

## 11. Guide utilisateur (français)

**Vente au comptoir.** Sans client, le POS propose *Sélectionner un client*, *Créer un client* ou *Continuer avec
Client comptoir*. Choisissez toujours la **modalité de paiement** et, s'il y en a plusieurs, le compte.

**Associer un client après la vente.** Ouvrez la commande (*Associer un client*) ou la facture brouillon
(*Identifier le client*), choisissez ou créez le client, vérifiez, indiquez le motif, confirmez. Impossible si une
facture officielle existe déjà ou si le mois est clôturé.

**Corriger un paiement.** Ouvrez la commande, cliquez sur le numéro du paiement, puis *Corriger le paiement*.
Choisissez la modalité, le compte, la référence, saisissez le motif, *Vérifier la correction*, lisez les conséquences,
*Confirmer la correction*. Ce n'est pas un remboursement : le montant et la date ne changent pas. Le montant erroné,
la mauvaise commande ou un doublon se traitent par *Annuler le paiement*, pas par la correction.

**Facture déjà émise.** Elle n'est jamais modifiée. Si la commande n'est pas livrée, *Corriger la commande* permet
d'émettre une nouvelle version. Sinon, signalez le cas à la comptabilité.

## 12. Historical corrections and diagnostics

Run `php artisan sales:customer-consistency-report` and `php artisan finance:payment-consistency-report`
(read-only, identifiers only). A finding is a question, not a verdict: `historical` entries can be legitimate. Nothing
is repaired automatically; each case needs evidence and an authorized user.

## 13. Production correction procedure (your known case)

To be carried out only after an approved deployment.

1. **Identify** the sale: order number, payment number, invoice number and status, month.
2. **Evidence:** the bank statement, terminal slip or cheque proving the method, account, amount and date. If the amount
   or date is wrong, stop: this feature does not apply.
3. **Customer identity:** a document from the customer (name or company, ICE, address). Search existing records first.
4. **Check the invoice state and delivery.** Official invoice and delivered order: the payment record can be corrected,
   the document and customer link cannot; get the accounting decision first.
5. **Snapshot** the database; note the payment page, order balance and both account balances.
6. **Preview** in the ERP: *Corriger le paiement* up to *Conséquences*; for a customer, up to the confirmation.
7. An authorized user confirms with a reason citing the evidence reference.
8. **Verify:** one posted payment with the right method and account; same order balance; account balances moved only as
   previewed; finance journal entry; related invoices as announced.
9. **Audit:** the correction history on the payment page and the audit log entry (actor, reason, time).
10. File the evidence. Never create a test transaction in production and never repair with SQL.

## 14. Open items

- Accounting decision on corrected documents for delivered sales (customer identity and payment method).
- Customer settlement and supplier payment forms still preselect bank transfer (Finance module).
- The invoice template prints no Sales Order reference; the receipt prints no change given.
- Arabic strings need a native review.
- Development dependency advisories.
