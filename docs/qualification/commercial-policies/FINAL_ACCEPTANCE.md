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

## Verification (local, sequential)
- SQLite PHPUnit per batch: CommercialPolicies + Policies 75/75 · Documents 156/156 · Returns + Exchanges 107/107 ·
  Finance 803/804 · Sales 353/353 · Attention + Payments 158/158 · MCP / invoice lifecycle 50/50 · PDF-related 352/353.
  Both failures are one test, `SupplierInvoiceAttachmentTest::test_content_is_sniffed_so_spoofed_extensions_and_client_mime_are_rejected`:
  Windows Defender quarantines its webshell / MZ fixtures (detections logged for exactly those temp files). It passed
  earlier in this batch; left to Linux CI.
- MySQL 8.4 races (`ma00_race_test`): 19/21 scripts run locally PASS (`transfer_receipt_race` left to CI), including the new `sourced_invoice_race` (6 sessions × 3 rounds, 0 deadlocks).
  `customer_assignment_race` and `payment_correction_race` FAIL with a deadlock **identically on baseline `ca40395`**:
  a pre-existing lock-order inversion between full-invoice issuance and payment correction / customer assignment, not
  introduced here; to be fixed separately.
- `finance:reconcile 1` on the CP-07 dataset: R-1..R-10 PASS, R-2 with a non-zero opening position.
- Frontend: `tsc --noEmit` clean; `npm run test:frontend` 181/181; `vite build` OK. `npm audit` 0; `composer audit` 0 after
  `masterminds/html5` 2.11.0 → 2.13.0.
- Browser (127.0.0.1:8140, `ma00_qa`): desktop FR light, AR RTL dark, 390 px mobile (same-origin iframes; the browser window
  cannot be resized) on the order panel, consolidated invoice, return and Policy Center. Screenshots in `evidence/`.
- Real PDF / XLSX in `evidence/`: partial and consolidated invoices, credit notes, invoices / receivables / collections exports.

## Limitations
- Exchanges are POS-only by design: the QA attempt on a back-office order was refused; the exchange path is covered by
  `SourcedExchangeTest`, not by the MySQL dataset.
- When the advance allocation made by a manual assignment is settled at once by the automatic oldest-due sync, the
  settlement row is recorded `auto` (amounts correct; audit `invoice_settlement.assigned` keeps the manual intent).
- "Remise HT (x %)" on a PDF mixing discounted and undiscounted lines shows the line rate (pre-existing renderer rule).
- GitHub CI has not run on these commits (no PR opened, as instructed).

## Decision
**GO for staging UAT of CP-01..CP-07** after green GitHub CI, the staging migrations and the read-only reports.
**NO-GO for production** until staging UAT passes and the pre-existing deadlock (customer assignment / payment correction
vs full-invoice issuance) is triaged.
