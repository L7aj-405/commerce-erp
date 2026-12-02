# Phase 02 — Customer, Sales Order and Invoice Integrity

Date: 2026-12-01. Branch: `hotfix/pos-transaction-integrity`. Local only: not pushed, not merged, not deployed.

## 1. Initial status and baselines

| Item | Value |
|---|---|
| Starting HEAD (Phase 01 report) | `bc014d89d03216364b567bff8fe54b0ebc6ddf45`, working tree clean |
| Phase 01 implementation | `7e202dc82abaf85e578631898826089e49a7e382` |
| `origin/main` (production baseline) | `7ecb4a2197a907b5f2832d3970342a206f672880`, unchanged after fetch |
| `origin/staging` | `80f08e9ca31fec25480d3190df173ef3ad6c8f99` |
| Finance workspace | `fix/fc-03-3-r-financial-integrity` at `9166489`; untracked files and stash untouched |

## 2. Verified source findings

- `UpdateInvoiceDraftAction` wrote customer text fields only: no `customer_id`, no order link.
- `CreateFullInvoiceFromSalesOrderAction` copies `customer_id` and snapshots from the order.
- A confirmed order is commercially immutable. The only existing way to change its customer was a commercial
  correction (revision), limited to unfulfilled orders and re-running reservations. It cannot serve a delivered
  counter sale.
- No customer reassignment action existed.

## 3. Existing customer and document architecture

"Client comptoir" is `sales_orders.customer_id` NULL, not a customer record.

| Record | Customer storage | How attribution is read | Effect of identification |
|---|---|---|---|
| Sales order | `customer_id` + snapshot | Unbilled balance, statements, history, profitability | **Written** |
| Invoice | own `customer_id` + snapshot | Invoiced receivable, aging | **Drafts written**; official ones block |
| Order payments | `customer_id` NULL | Through the order allocation | Follows the order; not written |
| Refunds, returns | none | Through the order | Follows the order; not written |
| Advances, instalments, promises, instruments, credit exceptions | own `customer_id` | Direct | Cannot exist for an anonymous order; if found, block |
| Credit notes | JSON snapshot of the invoice | Immutable | Only exist with an official invoice, which blocks |
| Delivery notes | recipient snapshot | Document only | Empty fields of **drafts** filled; issued untouched |
| Exchanges | addendum on the same order | Through the order | Follows the order |
| Sales order revisions | JSON history | Historical | Untouched |
| Quotations, follow-ups, out-of-stock articles, e-mail delivery log | own copy | Historical or work items | Untouched (see limitations) |
| Attention items | copied by detectors | Recomputed by the scan | Not written |

## 4. Approach

One domain action, `App\Actions\Sales\AssignSalesOrderCustomerAction`, serves both entry points.

Eligibility (`CustomerAssignmentEligibility`): a **confirmed Production order without a customer**. Payment and
fulfilment status do not matter. Blocked, with a French explanation, when:

1. an issued or superseded invoice exists;
2. a customer-bound finance record already references the order;
3. the sale date, or a payment, refund or return of the order, falls in a closed month;
4. the order is in Test Mode (customers are not sandboxed);
5. it is not confirmed (a draft is edited directly), or already has a customer.

An unpaid balance becomes the customer's exposure, so the existing credit guard is applied to the **remaining
amount** (no effect when enforcement is off or nothing is due). The order due date is not recalculated.

## 5. Files changed

New: `AssignSalesOrderCustomerAction`, `CustomerAssignmentEligibility`, `CustomerAssignmentSummary`,
`AnonymousInvoiceIdentityRule`, `SalesOrderCustomerController`, `AssignSalesOrderCustomerRequest`,
`CustomerConsistencyReportCommand`, one migration, `resources/js/components/customers/` (3 files), tests
(`SalesOrderCustomerAssignmentTest`, `customer_assignment_race.php`, `customer-assignment.test.ts` and a render helper).

Modified: `UpdateInvoiceDraftAction`, `IssueInvoiceAction`, `InvoiceController`, `SalesOrderController`,
`PosController` and `CustomerManager` (quick-form mapping moved into `quickAttributes`), `BusinessTimeline`
(new event; Pint also added blank lines between its constants), `config/platform.php`, `routes/web.php`,
`PosCustomerDialog`, `ContactForm`, the order and invoice pages, translations, `ci.yml` (one race step).

## 6. Workflow from the Sales Order

The customer card shows **Associer un client** → search existing customers, or fill the shared contact form (individual
or company) → confirmation preview (order, current status, customer and billing fields, **mandatory reason**) →
**Confirmer l'association**. Nothing is written before that single request. Cancelling writes nothing.

## 7. Workflow from the invoice draft

The draft shows "Client comptoir", the sentence "Ce client sera également associé à la commande d'origine et enregistré
dans votre base clients." and **Identifier le client**. The same dialog ends with **Enregistrer et associer le client**.

Synchronized in one transaction: customer record (if new), order, **every draft invoice of the order**, empty delivery
note draft fields, audit entry. The page then reloads from the server.

Prevention of the original defect, where identification is the applicable path (Production draft, no official invoice,
not a correction):

- saving customer identity text on an anonymous draft is refused, and those fields are read-only on screen;
- an older draft that already holds such text can be edited or cleared, but **cannot be issued** until the customer
  is identified or the fields are cleared. This also applies to issuance through MCP.

Behaviour change to note: a user without the new permission can no longer type a buyer name on a counter-sale invoice.

Once linked, invoice-specific billing details stay editable and never write to the customer record or the order.

## 8. Permissions

New `sales_orders.assign_customer`, listed in the role editor. The migration grants it to the **system Owner role
only**; Admin, sales employees and custom roles do not get it until an owner assigns it. Existing grants unchanged.

| Operation | Also required |
|---|---|
| Any | `sales_orders.view`, active store, store membership |
| Select an existing customer | `customers.view` |
| Create a customer | `customers.create` |
| From an invoice, or when the order has a draft invoice | `invoices.update_draft` |

All checks run in the action; hiding the button is only presentation.

## 9. Audit

Event `sales_order.customer_assigned` on the order, shown in its activity timeline: actor, organization, store, time;
old customer (none, with any previous free-text name); order, new customer id and name, created or reused, reason,
source (`sales_order` or `invoice`), source invoice, synchronized invoice and delivery note ids, operation id.
A new customer also produces the existing `customer.created` event. No customer data is added to error logs.

## 10. Atomicity and concurrency

One transaction with three deadlock retries. Locks, in the order invoice issuance uses them: customer credit terms,
the order's invoices, the order. The closed-month read takes the existing shared lock.

A resubmission is harmless: the same operation id (new customer) or the same existing customer returns success and
writes nothing; anything else is refused. Each dialog opening is one operation id.

MySQL race script, 3 rounds × 4 sessions, no deadlock: replays gave one customer; rival requests one winner; against
invoice issuance, order and invoice always agreed (issuance won every observed round); two unpaid orders against a
limit covering one accepted exactly one.

## 11. Financial and inventory invariants

Never written: payments, allocations, accounts, amounts, lines, taxes, discounts, stock, reservations, movements,
fulfilment, order and invoice numbers, due dates, issued documents. Verified by before/after comparison in a PHP test
(paid and delivered stock order) and in the browser run ([before-after.json](phase-02/before-after.json)).

## 12. Historical documents

`php artisan sales:customer-consistency-report [--organization=ID]` is read-only and prints identifiers only. It lists
invoices whose customer is free text, or differs from the order. Cancelled and Test invoices are excluded.

Orders with an official invoice are blocked; original documents, numbers and versions stay as they are. The existing
invoice correction creates a new version with the order's `customer_id`, which is empty for these orders, so it
cannot link a customer. **No migration or SQL repairs any historical record.** The diagnostic was not run on
production data.

## 13. Automated test results

| Command | Result |
|---|---|
| `php vendor/bin/phpunit tests/Feature/Sales/SalesOrderCustomerAssignmentTest.php` | 18/18 |
| Full suite, SQLite (`-d memory_limit=2G`) | **3125/3125** |
| MySQL 8.4: Finance, Payments, Documents, Sales, Pos, Tenancy, Sandbox, Exchanges, Contacts, UsersRolesPermissions | **NOT VERIFIED**: stopped by the system for low memory, no result produced |
| `php tests/Concurrency/customer_assignment_race.php --sessions=4 --rounds=3` (MySQL) | pass |
| `npm run test:frontend` | 138/138 |
| `npx tsc --noEmit -p .`, `npm run build` | pass |
| `vendor/bin/pint --test` on changed PHP files; `git diff --check` | pass |

The MySQL run was started once and was killed by the tool host because the machine was critically low on memory;
its log and report are empty. It was not restarted. This phase changes locking and queries, so those suites must pass
in CI or locally before release. Among the PHP tests, only SQLite has run for Phase 02; the MySQL evidence for this
phase is the race script and the browser runs.

**Not verified:** MySQL PHPUnit suites (targeted and full), the other CI race scripts, `composer audit`, `npm audit`, whole-repository Pint,
GitHub CI.

Coverage: C01–C10, I01–I06, I08–I12, S01–S05, F01–F10, F12 in the PHP test (C08 also in the
browser). I07 by the browser PDFs and a print-view assertion. **S06:** the Test Mode refusal is tested on the
eligibility rule only, not through a Test Mode request. **F11:** the credit limit refusal is tested; assignment of an
order that already has refunds or returns has no dedicated test (those records derive from the order). I11/I12 cover
issued and superseded invoices.

## 14. Browser evidence

Headless Chrome, temporary profile, synthetic local database. Final run: **38/38, no uncaught page errors.** The Phase 01
browser suite was re-run on the final build: **53/53**. The driver scripts are temporary files, not in the repository.

| Scenario | Result |
|---|---|
| A. Anonymous bank sale, existing customer, invoice | Pass: order, profile and invoice linked; nothing financial changed |
| B. New company from the invoice draft | Pass: one record, order and invoice linked, history, issued |
| C. Cancel before confirmation | Pass: no customer, order or invoice change |
| D. Sales employee | Pass: explanation, no action; direct request 403 |
| E. Historical issued invoice | Pass: blocked, direct request 422, row unchanged, reported by the diagnostic |

Screenshots: [order](phase-02/01-order-anonymous.png), [preview](phase-02/02-confirmation-preview.png),
[draft](phase-02/03-invoice-draft-anonymous.png), [new company](phase-02/04-new-company-form.png),
[identified](phase-02/05-invoice-identified.png), [blocked](phase-02/06-official-invoice-blocked.png),
[restricted](phase-02/07-restricted-role.png), [phone dark](phase-02/08-phone-dark.png),
[Arabic](phase-02/09-tablet-arabic.png). Tested sizes: 1440, 820 and 390 pixels wide.

## 15. Generated PDFs (downloaded through the application and inspected)

| File | Checked on the rendered page |
|---|---|
| [A](phase-02/A-invoice-existing-customer.pdf) 1/2026 | Studio Atlas SARL, phone, e-mail (the record has no address or ICE); VIREMENT; 1 190,00 + 238,00 = 1 428,00 |
| [B](phase-02/B-invoice-new-company.pdf) 2/2026 | Company, address, phone, e-mail, ICE 009999999000011; VIREMENT; same amounts |
| [E](phase-02/E-invoice-historical.pdf) 3/2026 | Historical free-text name, unlinked, as issued |

**The invoice template prints no Sales Order reference** (`resources/views/documents/invoice/v1.blade.php`), so that
item could not appear on the PDF. The link is held by the invoice record and shown on screen. The template was not
changed. On a company invoice the name appears twice (title and company line); this is the existing template.
The footer shows stray separators because the demo seller profile is empty.

## 16. Finance test failure

Cause: the receivables aging test dated an order relative to today while the page ages at month end, so it failed from
the 1st to the 10th. Commit `cc625bb` freezes the date. It is the same test change as `9166489` (identical resulting
file); assertions unchanged, no application code, documentation edit of that commit not included.

## 17. Known limitations

1. Official invoices of anonymous orders cannot be linked (Phase 03).
2. Replacing an already identified customer is not supported.
3. Quotations, follow-ups, out-of-stock articles and the e-mail log keep their earlier empty customer.
4. Correction drafts and Test invoices still accept free-text identity.
5. A company's contact person is not stored by the quick customer form. It is hidden in the new dialog; the POS quick
   form still shows it and drops it (existing behaviour).
6. No server-side duplicate refusal: the dialog searches first and the shared form shows its duplicate hints. Records
   are never merged.
7. An anonymous sale in a closed month needs the month reopened.
8. The role editor shows the permission with its English catalogue name; granting it there was not browser-tested.
9. Arabic strings need a native review. No human, touch device, screen reader or non-Chrome testing.

## 18. Decisions made without explicit product guidance

- Owner-only default grant.
- Free-text identity refused, and issuance blocked, on eligible anonymous drafts.
- Closed months block the association.
- Credit control applies to the unpaid balance; due date unchanged.
- All draft invoices of the order are overwritten with the customer's record, replacing any hand-typed values (the
  preview shows the chosen customer, not the previous draft text).
- Empty fields of delivery note drafts are filled without requiring a delivery note permission.
- A request for the same customer already linked is treated as success.

## 19. Requirements for Phase 03

1. Correction path for official invoices of anonymous or wrongly named orders, through new versions or credit notes,
   preserving originals. Start from the diagnostic report.
2. Remove the cash default in `resources/js/pages/Sales/Orders/Show.tsx` (line 298, `blankPayment`) and
   `resources/js/pages/Sales/Exchanges/Show.tsx` (line 39).
3. Historical payment method and account correction, as planned.
4. Decide on printing the Sales Order reference on new invoice template versions.

## 20. Deployment notes

One migration (permission only). After release an owner must grant the permission to the roles that need it. Running
POS and invoice screens need a reload. Run the diagnostic after release to size the historical cases.

## 21. Commits

| Commit | Content |
|---|---|
| `cc625bb` | Test-only Finance date correction |
| `70e1e7bccf4a9cff232a0487c99d1b7478b3c061` | `feat(sales): synchronize customer identity across orders and invoice drafts` |
| (following) | This report and evidence |

## 22. Recommendation

**Conditional GO for Phase 03**, subject to your review. **NO-GO for release** until the MySQL suites pass. Before any release: run GitHub CI, grant the permission deliberately,
and have a user try both entry points.
