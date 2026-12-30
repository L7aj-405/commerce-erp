# PR description (draft — not opened)

**MA-00 stabilisation + commercial policies CP-01..CP-07: partial / multiple BL, partial and consolidated invoices,
invoice-level settlement, returns on sourced invoices, Policy Center**

Base: `staging` (0 commits behind, no conflict in a dry-run merge).

## What changes
- Policy Center (`/settings/commercial-policies`): organization sections for delivery and invoicing modes, customer
  overrides with effective value and source, incompatible combinations refused server-side.
- CP-03: partial / multiple delivery notes (document only; stock still leaves at hand-over).
- CP-04: partial invoices (by quantities or by BL) and consolidated invoices across a customer's orders, attributed line
  by line in `invoice_line_sources`; full invoices unchanged.
- CP-05: invoice-level settlement (`invoice_settlements`, automatic oldest-due + manual assignment), debt counted once.
- CP-06: returns attributed to the invoice line, credit notes on partial / consolidated invoices, per-line disposition,
  quarantine inspection (release / write-off), exchanges on partially invoiced POS sales.
- Read-only `invoices:source-report`; MySQL-safe rollback of the CP-03 migration.
- Security: `masterminds/html5` 2.13.0.

## Pre-PR stabilisation
- **Deadlocks fixed by lock order, not retries** — one ERP order: sales orders → customer credit terms → invoices (by
  primary key) → allocations → payments. Customer assignment and payment correction were the two paths taking invoices
  before orders (MySQL traces in `evidence/`); `customer_assignment_race` and `payment_correction_race` now pass 5/5 runs
  each with 0 InnoDB deadlocks; the credit limit still holds under concurrent assignment.
- **Manual settlement traceability**: a manual assignment is ONE `manual` row with actor and reason (it was recorded
  `auto` + `release` when the advance had to be allocated on the way); amounts unchanged; regression test added.
- **PDF discount label**: a rate is shown on the totals row only when every line carries that same percentage.

## Migrations
5 additive migrations: 1 for CP-01/02, 4 for CP-03..06, deterministic backfill. EX-01's migration is already in
staging (PR #102). Verified backup → `migrate:status` → `migrate --force` → `invoices:source-report` →
`finance:reconcile` → `/system-health`. **Rolling back the code after a partial / consolidated invoice is issued is
unsafe: recovery is forward-fix** (MIGRATION_PLAN.md §5).

## Evidence
FINAL_ACCEPTANCE.md, FINANCIAL_RECONCILIATION.md, MIGRATION_PLAN.md, `evidence/` (PDF, XLSX, screenshots, logs,
deadlock traces).

## Known limitations
- `SupplierInvoiceAttachmentTest::test_content_is_sniffed…` is verified by Linux CI only (Windows Defender locally).
- Back-office exchanges are not supported (POS only, by design).

🤖 Generated with [Claude Code](https://claude.com/claude-code)
