# CP-01 → CP-07 — Final acceptance (branch `feat/ma-00-erp-stabilisation`)

## Status per item
| Item | Status | Evidence |
|---|---|---|
| CP-00 discovery | Done | CURRENT_COVERAGE.md |
| CP-01 policy center + resolver + inheritance + history | **Done** | `/settings/commercial-policies`; audit `commercial_policy.updated` |
| CP-02 payment requirement, timing, terms, messages | **Done** | enforced server-side at issue |
| CP-03 partial / multiple BL | **Done** | `PartialDeliveryNotesTest`; BL is document-only; quantities panel on the order |
| CP-04 partial / consolidated invoices | **Done** | `PartialInvoicingTest` (4 000 + 6 000 = 10 000; one consolidated invoice from BL of two orders); `invoice_line_sources`; order panel and customer consolidated page |
| CP-05 invoice-level settlement | **Done** | `InvoiceSettlementTest` (advance 3 000 → inv1 due 1 000, inv2 6 000, exposure 7 000, cash 3 000; over-allocation refused; consolidated debt counted once); settlement panel on the invoice. Cheques / effets keep their existing lifecycle and count only once cleared |
| CP-06 returns, credit notes, exchanges, per-line disposition | **Done** | `SourcedReturnsTest` (2 units of inv1 → 2 000 credit, originals preserved), `SourcedExchangeTest`; quarantine inspection / release / write-off; no double credit, refund or movement |
| Policy Center integration | **Done** | `PolicyCenterIntegrationTest` (org sections, incompatible combination refused, customer override wins, HTTP entry points, source report); MCP invoice issuance reuses only full drafts |
| CP-07 integrated acceptance | **Done**, limitations below | FINANCIAL_RECONCILIATION.md, `evidence/` |

## Safeguards
No parallel engine: partial invoices are ordinary `invoices` rows (own number and family, scope `partial` / `consolidated`);
credit notes, payments and stock movements are the existing ones. `invoice_line_sources` and `invoice_settlements` only
attribute existing quantities and money. Additive migrations, tenant composite FKs, issued documents never recalculated,
bcmath decimals, every policy off by default. Sourced issuance and manual settlement take their row locks before any read
(MySQL REPEATABLE READ; `tests/Concurrency/sourced_invoice_race.php`, added to CI).

## Pre-PR stabilisation (FIX-01 → FIX-05)
**One ERP lock order:** sales orders (ascending id) → customer credit terms → invoices (by primary key) → payment allocations
→ payments / refunds → number family / settlements. Issuance (full and sourced), confirmation, POS additions, reversal and
settlement already followed it; customer assignment and payment correction did not.

| Fix | Root cause (MySQL traces in `evidence/deadlock_*.trace.txt`) | Correction |
|---|---|---|
| FIX-01 customer assignment | Assignment locked credit terms → invoices → order; issuance locks order → invoice. Trace: issuance holds `sales_orders` X, waits `invoices` PRIMARY; assignment holds `invoices` PRIMARY, waits `sales_orders`. Second trace: assignment's `invoices … where sales_order_id … for update` ran on `invoice_org_id_unique` (next-key X over the organization's invoices) and waited for the invoice issuance held, while issuance's `invoice_line_sources` FK check waited for an S lock on that index entry. | `AssignSalesOrderCustomerAction`: order first, then customer terms, then invoices locked **by primary key** (ids read once the order is held; every invoice creator locks the order first). The order is locked without eager loads so the customer lock precedes the first consistent read — the reorder first broke the credit limit (race scenario D: 2 orders accepted under a 1-order limit) until eager loads moved after the customer lock. |
| FIX-02 payment correction | Correction locked invoices → allocations → orders; issuance order → invoice. Trace: issuance holds `sales_orders` X, waits `invoices`; correction holds `invoices`, waits `sales_orders` (4 of 6 runs). | `CorrectPaymentAction`: orders (ids read before the transaction) → invoices by primary key → allocations → payment → account. If the payment gained an allocation to another, unlocked order meanwhile, the correction is refused (nothing changed) instead of locking out of order. |
| FIX-03 manual settlement recorded `auto` | During `assign`, the opening `sync` and the advance allocation's recalculation attributed the payment's money oldest-due-first (`auto`); `assign` then moved it (`release` + `manual`). | `InvoiceSettlementLedger`: while a manual assignment runs, the automatic step leaves that payment's free money alone; the user's amount is ONE `manual` row with actor and reason; a final `sync` attributes any money the user did not assign exactly as before. Amounts unchanged; no payment created. Test `test_a_manual_assignment_through_the_advance_is_recorded_as_manual_with_actor_and_reason` fails on the previous code (auto 3 000 on invoice 1) and passes now. |
| FIX-04 PDF discount label | "Remise HT (x %)" appeared when all *discounted* lines shared a rate, ignoring undiscounted lines (consolidated 4/2026: 500 on 11 000 labelled 10 %). | Invoice and quotation renderers show a rate only when EVERY line carries that same percentage; otherwise "Remise HT" with the amount, line discounts unchanged in the REMISE HT column. Totals unchanged; R-6 (documents = snapshots) PASS. `evidence/facture-4-2026-groupee.pdf` regenerated. |
| FIX-05 | `transfer_receipt_race` had not run locally. | Run: PASS. |

No retry was added: deadlocks are removed by ordering, and `InnoDB deadlocks +0` is asserted by the scripts.

## Verification (local, sequential)
**Pre-PR stabilisation (after FIX-01..04):**
- MySQL races (`ma00_race_test`): `customer_assignment_race` 5/5 runs PASS, `payment_correction_race` 5/5 PASS, all with
  InnoDB deadlocks +0 (before: assignment 2 deadlocks per run; correction deadlocked in 4 of 6 runs). With CI arguments:
  `sourced_invoice_race`, `invoice_issuance_race`, `transfer_receipt_race`, `financial_integrity_race`,
  `customer_settlement_credit_race`, `exchange_settlement_race`, `order_correction_race`, `closed_period_race`,
  `number_sequence_race`, `contacts_activation_race`: all PASS. CI race list unchanged (one script added earlier, none removed).
- SQLite PHPUnit: `InvoiceSettlementTest` 6/6 · `InvoiceDiscountConditionalTest` 3/3 · CommercialPolicies + Payments 136/136 ·
  Documents 157/157 · Returns + Exchanges 107/107 · assignment / correction / quotation PDF files 111/111 ·
  credit-limit files 143/143.

**Earlier acceptance run (before FIX-01..04, unchanged areas):**
- SQLite PHPUnit per batch: CommercialPolicies + Policies 75/75 · Documents 156/156 · Returns + Exchanges 107/107 ·
  Finance 803/804 · Sales 353/353 · Attention + Payments 158/158 · MCP / invoice lifecycle 50/50 · PDF-related 352/353.
  Both failures are one test, `SupplierInvoiceAttachmentTest::test_content_is_sniffed_so_spoofed_extensions_and_client_mime_are_rejected`:
  Windows Defender quarantines its webshell / MZ fixtures (detections logged for exactly those temp files). It passed
  earlier in this batch; left to Linux CI.
- MySQL 8.4 races at that time: 19/21 PASS; the two failures were the deadlocks fixed by FIX-01/02 (they failed identically on `ca40395`).
- `finance:reconcile 1` on the CP-07 dataset: R-1..R-10 PASS, R-2 with a non-zero opening position.
- Frontend: `tsc --noEmit` clean; `npm run test:frontend` 181/181; `vite build` OK. `npm audit` 0; `composer audit` 0 after
  `masterminds/html5` 2.11.0 → 2.13.0.
- Browser (127.0.0.1:8140, `ma00_qa`): desktop FR light, AR RTL dark, 390 px mobile (same-origin iframes; the browser window
  cannot be resized) on the order panel, consolidated invoice, return and Policy Center. Screenshots in `evidence/`.
- Real PDF / XLSX in `evidence/`: partial and consolidated invoices, credit notes, invoices / receivables / collections exports.

## Limitations
- Exchanges are POS-only by design: the QA attempt on a back-office order was refused; the exchange path is covered by
  `SourcedExchangeTest`, not by the MySQL dataset.
- `SupplierInvoiceAttachmentTest::test_content_is_sniffed…` cannot run on this workstation (Windows Defender quarantines
  its fixtures; Defender untouched, test unchanged): Linux CI is its verification.
- Settlement rows written by the previous code before FIX-03 (QA data only) keep their `auto` / `release` kinds: the ledger
  is append-only and is not rewritten.
- GitHub CI has not run on these commits (no PR opened, as instructed). Full suites were not re-run locally.

## Decision
**GO for opening the PR to `staging`**: no known failing check locally; the branch is 0 commits behind `origin/staging`
and merges without conflict (`git merge-tree`, dry run). Merge only after green GitHub CI (SQLite + MySQL allowlist +
race job).
**GO for staging UAT** after the staging migrations (MIGRATION_PLAN.md §3) and the read-only reports.
**NO-GO for production** until staging UAT signs off.
