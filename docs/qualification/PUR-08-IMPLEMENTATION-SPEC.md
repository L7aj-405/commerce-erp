# PUR-08 — Complete supplier financial management: implementation specification

Status: **written** (2026-12-26). Source scope: `PUR-INV-00-MASTER-ROADMAP.md` §4 "PUR-08" (R-18, P-17 duplicates, P-38).
Baseline: PUR-07 (credit notes, credit allocations, obligation remaining net of credit). Derived rules are P8-*; none needs
an owner decision (they follow the roadmap architecture and the customer-advance design FC4-FIN-01).

## 0. Rules
| ID | Rule |
|---|---|
| P8-1 | An **advance** is a posted outgoing payment to a supplier whose allocations are less than its amount (`is_advance`). Cash leaves once, on the payment date; the unallocated remainder is the advance. Only the remainder can be allocated later. Existing payment rows are never changed |
| P8-2 | Advance allocation = a new `finance_outgoing_payment_allocations` row with an `effective_date` (one row per payment and obligation, the existing unique key: to change it, de-allocate and allocate the new total) (default today, ≥ payment date, ≤ today, open period). Every existing "paid" figure counts it automatically; cash figures still use the payment date |
| P8-3 | De-allocation of an advance allocation (the house pattern of customer advances: the row is removed, the audit keeps it): only for an allocation made after the payment (`effective_date` not null) whose effective date is in an open period; the amount returns to the advance. Allocations recorded with the payment are reversed only by reversing the payment (unchanged rule) |
| P8-4 | Same supplier, same currency, store rule as payments; Σ allocations ≤ payment amount; each ≤ obligation remaining not committed |
| P8-5 | **Statement** per supplier and period: opening balance, then approved invoices (+ TTC, invoice date), approved credit notes (−, credit-note date), posted payments incl. advances (−, payment date), reversals of payments (+, reversal date), voided credit notes (+, void date); closing balance. Balance > 0 = owed to the supplier; < 0 = prepaid / credit to receive. Foreign currencies are separate statements (never summed) |
| P8-6 | **Aging** as of a date: open obligations remaining as of that date (planned − cash allocations effective ≤ date − credit allocations ≤ date), buckets *non échu*, 1–30, 31–60, 61–90, > 90 days past due; plus unallocated advances and unallocated credits as of the date, per supplier and currency |
| P8-7 | Purchase journal = approved supplier invoices (+) and approved credit notes (−) by document date; purchase VAT = same by tax rate (base HT, TVA); a voided document appears in its own period as a reversal, never by rewriting the past period |
| P8-8 | Duplicate payable warning (P-17): creating a manual supplier obligation whose supplier + amount (± 0.01) + month, or reference, matches an approved supplier-invoice installment → warning with a confirmation, never a silent block |
| P8-9 | Supplier-invoice fiche (P-38): internal record of a received invoice (not a reissue), template `documents.supplier_invoice.v1`; print / PDF / e-mail through the existing document service |
| P8-10 | Accountant dossier: supplier-invoice register, purchase journal, purchase VAT and the invoice attachments for the period, as optional parts of the existing package |

## 1. Current state
- `RecordFinanceOutgoingPaymentAction` requires Σ allocations = amount; allocations of up to 100 obligations are accepted
  (multi-invoice backend). No advance, no supplier statement or aging; exports `supplier_obligations`,
  `supplier_balances`, `disbursements` only; accountant package covers customer documents.

## 2. Target
- Migration: `finance_outgoing_payments.is_advance` (bool, default false), `finance_outgoing_payment_allocations.effective_date`
  (nullable date), `allocated_by_user_id` (nullable). No backfill (legacy rows: not advances, effective = payment date).
- `RecordFinanceOutgoingPaymentAction`: with `is_advance` (supplier required, `finance.outgoing_payments.manage`),
  Σ allocations ≤ amount (0 allowed); otherwise unchanged (= amount).
- `ManageSupplierAdvanceAction::allocate / deallocate`; `SupplierAdvanceBalance` (available = amount − Σ allocations,
  posted payments only).
- `SupplierStatementService`, `SupplierAgingReport` (modelled on `CustomerStatementService` / `CustomerAgingReport`).
- Export Studio: `purchase_journal`, `purchase_vat`, `supplier_ledger`, `supplier_invoices`, `supplier_installment_plans`,
  `supplier_aging`.
- Supplier fiche tabs: Relevé, Balance âgée, Avances, Avoirs; multi-invoice payment dialog; advance dialog.
- Supplier-invoice fiche PDF + e-mail; accountant package parts.

## 3. Lock order
Payment (as level 7 document) → obligations ascending (13) → allocations; closed-period share lock (13); sequences (14).
Advance allocation: payment FOR UPDATE → obligations ascending → the calculator's locked reads.

## 4. Tasks
| Task | Content | Owner |
|---|---|---|
| T01 | Migration, payment action advance mode, advance allocate / deallocate, balance service | Opus |
| T02 | Statement and aging services | Opus |
| T03 | Export Studio reports (six) | Sonnet, reviewed |
| T04 | Supplier fiche tabs, advance and multi-invoice payment dialogs (FR + AR) | Sonnet |
| T05 | Supplier-invoice fiche PDF / e-mail, accountant package parts, duplicate warning | Sonnet |
| T06 | Tests, race (one advance allocated to two invoices concurrently) | Sonnet, reviewed |

## 5. Invariants
- F-1 Σ allocations of a payment ≤ amount (= amount when not an advance).
- F-2 Statement closing(t) = opening(t) + Σ movements; opening(t2) = closing(t1) for consecutive periods.
- F-3 Σ aging buckets = Σ open remaining as of the date; today's aging = `FinanceObligationCalculator::values()` remaining.
- F-4 Purchase journal total for a period = Σ approved invoices − Σ approved credit notes of that period ± voids.
- F-5 Payables identity (R-5 of PUR-07) extended: supplier balance = Σ invoices − Σ credits − Σ posted payments
  (advances included).

## 6. Tests and UAT
Advance 5 000 → invoice 8 000 approved → allocate 5 000 → remainder 3 000 by cheque through the instrument lifecycle →
statement (opening 0, +8 000, −5 000, −3 000 = 0), aging (nothing open), journal, VAT, ledger, dossier. Races: one advance
allocated to two invoices concurrently (Σ ≤ amount).

## 7. Migration notes
Additive columns with defaults; legacy manual obligations duplicating invoices are listed by the duplicate warning only.

## 8. Implementation notes (filled as tasks land)

Commits: `dbb1778` T01/T02 · `e93ab3b` duplicate payable warning (P8-8, server side) · `c1f063c` advance race ·
`b29446f` advance lock order · `8e3ec08` aging fixes · `cbd0b4c` T03 exports · `c2b0994` fixes + tests · `4883614` P8-10 ·
T04/T05 UI commit. Nothing executed: all validation pending (see `PUR-INV-TEST-REGISTER.md`).

- **Advance = flag on an existing payment row** (`is_advance`); no new payment type, no change to existing rows. Legacy
  allocations keep `effective_date` null and take effect on their payment date.
- **Lock order**: allocation and de-allocation lock obligations ascending, then the advance payment, then the closed-period
  guard — the same order as payment reversal (a first draft had the payment first: deadlock risk, fixed in `b29446f`).
- **Reversal of an advance** with later allocations reverses the whole payment: every allocation of it stops counting as
  paid (status `reversed`), the obligations reopen. De-allocate first to keep part of the settlement. Accepted behavior.
- **HTTP**: the existing payment endpoint keeps `allocations min:1`; advances have their own endpoint (T04).
- **Duplicate payable warning** compares a manual supplier obligation with approved-invoice installments only (same
  supplier and currency; amount ± 0.01 in the same month, or the invoice number as reference). `confirm_duplicate` records it.
- **Statement** dates timestamp-based movements (voids, reversals, cancellations) by their business day in the organization
  time zone; originals stay on their own date (F-2 continuity).
- **Aging as of D** uses the as-of rules of P8-6; a backdated payment changes past figures like any as-of report.
- **Aging fixes (`8e3ec08`)**: the as-of bound is the start of the next local day (half-open); documents are dated exactly as
  on the statement (invoice date, creation day, credit-note date); an advance allocation cannot predate its debt.
- **Advance balance** locks only the advance being allocated (locking all of the supplier's advances could deadlock two
  allocations from two advances); an idempotent replay compares only the allocations recorded with the payment.
- **Export permissions**: journal, VAT and the invoice register need `supplier_invoices.view`; ledger, installment
  schedule and aging show outgoing money and also need the month-end disbursement export pair. Live only; rows limited to
  the member's stores; currencies never summed. The generic `ExportStudioTest` provider skips the six keys (no supplier
  fixture data); `PurchaseReportsPur08Test` covers every template.
- **Accountant dossier (P8-10)**: four optional parts (journal, VAT, supplier-invoice register, attachments of the month's
  approved invoices — at most 300 files / 100 MB, the rest listed in `A_TELECHARGER_SEPAREMENT.txt`).
- **Known limitations**: a manual obligation appears on the statement at its creation day with its current planned amount
  (an edit before any payment changes past statements; edits after a payment are blocked); a statement restricted to some
  stores leaves out payments recorded without a store; a backdated cash payment can predate its obligation.

