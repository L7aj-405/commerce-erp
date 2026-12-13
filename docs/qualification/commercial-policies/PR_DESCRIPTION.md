# PR description (draft — not opened)

**MA-00 stabilisation + commercial policies CP-01..CP-07: partial / multiple BL, partial and consolidated invoices,
invoice-level settlement, returns on sourced invoices, Policy Center**

## What changes
- Policy Center (`/settings/commercial-policies`): organization sections for delivery and invoicing modes, customer
  overrides with effective value and source, incompatible combinations refused server-side.
- CP-03: partial / multiple delivery notes (document only; stock still leaves at hand-over).
- CP-04: partial invoices (by quantities or by BL) and consolidated invoices across a customer's orders, attributed line
  by line in `invoice_line_sources`; full invoices unchanged.
- CP-05: invoice-level settlement (`invoice_settlements`, automatic oldest-due + manual assignment), debt counted once.
- CP-06: returns attributed to the invoice line, credit notes on partial / consolidated invoices, per-line disposition,
  quarantine inspection (release / write-off), exchanges on partially invoiced POS sales.
- Read-only `invoices:source-report`; MySQL-safe rollback of the CP-03 migration; lock-first sourced issuance and assignment.
- Security: `masterminds/html5` 2.13.0.

## Migrations
Four additive migrations + deterministic backfill (MIGRATION_PLAN.md). Staging: backup → `migrate --force` →
`invoices:source-report` → `finance:reconcile` → `/system-health`.

## Evidence
FINAL_ACCEPTANCE.md, FINANCIAL_RECONCILIATION.md, `evidence/` (PDF, XLSX, screenshots, logs).

## Known limitations
Pre-existing deadlock in `customer_assignment_race` / `payment_correction_race` (same on `ca40395`); back-office
exchanges not supported (POS only); see FINAL_ACCEPTANCE.md.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
