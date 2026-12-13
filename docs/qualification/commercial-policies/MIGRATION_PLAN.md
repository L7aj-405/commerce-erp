# Migration plan

Expand-and-migrate only: every change is additive, nothing is dropped, renamed or rewritten. Backfills are
deterministic (no inference); records that cannot be attributed are left as they are and listed read-only by
`php artisan invoices:source-report`. No destructive database operation is part of this plan.

## 1. What this branch adds (exactly 5 migrations, same list against `origin/main` and `origin/staging`)

### 1a. CP-01 / CP-02 — one migration
| Migration | Change | Backfill | Reversible |
|---|---|---|---|
| `2026_12_13_000001_add_invoice_timing_to_customer_financial_terms` | `customer_financial_terms.invoice_timing` NULL | none (NULL = inherit) | yes, at any time (old code ignores the column) |

### 1b. CP-03 → CP-06 — four migrations
| Migration | Change | Backfill | Reversible |
|---|---|---|---|
| `2026_12_14_000001_add_partial_delivery_notes` | `delivery_notes.scope` (default `full`), `delivery_note_lines.ordered_quantity` NULL, index `dnl_org_order_line_idx`, `customer_financial_terms.partial_delivery_notes` NULL | none: existing BL stay `full` | schema yes (see MySQL note) |
| `2026_12_14_000002_create_invoice_line_sources` | `invoices.scope` (default `full`), `customer_financial_terms.partial_invoicing` NULL, table `invoice_line_sources` (tenant composite FKs) | every production invoice line that references an order line gets ONE source row with its own quantity and amounts (single `insertUsing`) | schema yes |
| `2026_12_14_000003_create_invoice_settlements` | table `invoice_settlements` (append-only, signed rows) | none | schema yes |
| `2026_12_14_000004_add_return_invoice_sources_and_condition_stock` | `customer_return_lines.invoice_line_id` NULL (composite FK), `customer_return_lines.disposition` NULL, table `inventory_condition_movements` | none | schema yes |

Behaviour is unchanged until an administrator enables partial BL / partial or consolidated invoicing (platform default: off).
A delivery note is a *document only*: issuing one never moves stock (the physical hand-over does).

**MySQL rollback note (fixed in `fd203af`).** MySQL adopts `dnl_org_order_line_idx` for the existing
`delivery_line_sales_fk (organization_id, sales_order_line_id)` and drops the FK's implicit index; `down()` keeps that index
when the FK uses it (error 1553 otherwise) and is idempotent; `up()` creates it only when absent.

### 1c. Not part of this branch — EX-01 Export Studio
`2026_12_12_000001_create_export_templates_tables` belongs to EX-01, already merged into `main` and `staging` (PR #102).
It is listed only because a staging database last deployed before PR #102 may still show it **Pending** in
`php artisan migrate:status`; it then runs with the same `migrate --force`, before the five migrations above (date order).

## 2. Verified on MySQL 8.4 (`ma00_qa`, 2026-12-13)
1. `mysqldump` backup; **restore verified**: the QA database was restored from that dump during QA and re-migrated.
2. `migrate --force` → 4 CP-03..06 migrations DONE; backfill 3 production invoice lines → 3 sources; `invoices:source-report` clean.
3. `migrate:rollback --step=4 --force` → DONE (index kept by design), then `migrate --force` → DONE, 3 sources (deterministic).
4. After the CP-07 dataset: `finance:reconcile 1` R-1..R-10 PASS (FINANCIAL_RECONCILIATION.md).

## 3. Deployment order (staging, then production)
1. **Verified backup** (§4) — not optional.
2. `php artisan migrate:status` — expect the five migrations of §1 (and EX-01 if §1c applies) as Pending, nothing else.
3. `php artisan migrate --force` (`RUN_MIGRATIONS=false` in the image: manual).
4. Read-only checks: `php artisan invoices:source-report`, `php artisan inventory:transit-hold-report`,
   `php artisan finance:reconcile <org>` (no variance), `/system-health` (no pending migration).
5. Leave partial BL / partial and consolidated invoicing **off** until staging UAT signs off.

## 4. Verified backup
1. `mysqldump --single-transaction --routines --triggers --no-tablespaces <db> > pre-cp.sql` (plus the platform's own backup).
2. Restore it into a scratch database (`<db>_restore_check`), never over the live one.
3. On the scratch copy: `php artisan migrate:status` matches the live database; row counts of `invoices`, `invoice_lines`,
   `payments`, `payment_allocations`, `credit_notes`, `stock_movements` match; `finance:reconcile <org>` gives the same result.
4. Only then migrate the live database. Keep the dump until the release is accepted.

## 5. Rollback and recovery — forward-fix once sourced invoices exist
- **Before any partial BL, partial / consolidated invoice, invoice settlement or per-line return disposition exists:**
  reverting the code is safe; the schema may stay (old code ignores it) or be rolled back with `migrate:rollback --step=4`
  (CP-03..06), then `--step=1` for CP-01/02.
- **After a partial or consolidated invoice has been issued, rolling back to the old application code is UNSAFE.**
  The old code reads a sourced invoice as the full invoice of its primary order: it would double the customer's debt on a
  consolidated invoice, ignore invoice-level settlements and let the same quantities be invoiced again. Rolling the schema
  back would also delete `invoice_line_sources` / `invoice_settlements`, the only record of what each issued invoice bills
  and who paid it. Issued invoices are legal documents and are never deleted or renumbered.
- **Recovery is forward-fix:**
  1. Stop new sourced documents: switch partial BL and partial / consolidated invoicing off in the Policy Center
     (organization sections; customer overrides back to *inherit*). Existing documents stay readable and payable.
  2. Diagnose with the read-only reports (`invoices:source-report`, `finance:reconcile`).
  3. Ship a code fix on top of this release (a new additive, audited migration if data must be corrected).
  4. Correct issued documents only through the existing documents: credit notes, payment correction / reversal.
  5. Restoring the backup is a last resort for a corrupted database only: it discards every operation since the backup.
