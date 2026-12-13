# Migration plan

Expand-and-migrate only: every change is additive, nothing is dropped, renamed or rewritten. Backfills are
deterministic (no inference); records that cannot be attributed are left as they are and listed read-only by
`php artisan invoices:source-report`.

## Schema changes on this branch
| Migration | Change | Backfill | Reversible |
|---|---|---|---|
| `2026_12_13_000001_add_invoice_timing_to_customer_financial_terms` | `customer_financial_terms.invoice_timing` NULL | none (NULL = inherit) | yes |
| `2026_12_14_000001_add_partial_delivery_notes` | `delivery_notes.scope` (default `full`), `delivery_note_lines.ordered_quantity` NULL, index `dnl_org_order_line_idx`, `customer_financial_terms.partial_delivery_notes` NULL | none: existing BL stay `full` | yes (see note) |
| `2026_12_14_000002_create_invoice_line_sources` | `invoices.scope` (default `full`), `customer_financial_terms.partial_invoicing` NULL, table `invoice_line_sources` (tenant composite FKs) | every production invoice line that references an order line gets ONE source row with its own quantity and amounts (single `insertUsing`) | yes |
| `2026_12_14_000003_create_invoice_settlements` | table `invoice_settlements` (append-only, signed rows) | none: only partial / consolidated invoices are settled per invoice | yes |
| `2026_12_14_000004_add_return_invoice_sources_and_condition_stock` | `customer_return_lines.invoice_line_id` NULL (composite FK), `customer_return_lines.disposition` NULL, table `inventory_condition_movements` | none: existing returns keep their header disposition | yes |

Behaviour is unchanged until an administrator enables partial BL / partial or consolidated invoicing (platform default: off).
**Correction of the earlier plan:** a delivery note is a *document only* — issuing one never moves stock (the physical
hand-over does) — so partial BL could be built without tying BL lines to stock consumption.

**MySQL rollback note (fixed in `fd203af`).** MySQL adopts `dnl_org_order_line_idx` for the existing
`delivery_line_sales_fk (organization_id, sales_order_line_id)` and drops the FK's implicit index; `down()` therefore keeps
that index when the FK uses it (dropping it is refused, error 1553) and is idempotent; `up()` creates it only when absent.

## Verified on MySQL 8.4 (`ma00_qa`, 2026-12-13)
1. `mysqldump` backup (local scratch).
2. `php artisan migrate --force` → 4 migrations DONE; backfill: 3 production invoice lines → 3 sources; `invoices:source-report` clean.
3. `migrate:rollback --step=4 --force` → DONE (index kept by design), then `migrate --force` → DONE, 3 sources (deterministic).
4. After the CP-07 dataset: `finance:reconcile 1` R-1..R-10 PASS (FINANCIAL_RECONCILIATION.md).

## Deployment order (staging, then production)
1. Backup (organization backups include `invoice_line_sources`, `invoice_settlements`, `inventory_condition_movements`).
2. `php artisan migrate --force` (`RUN_MIGRATIONS=false` in the image: manual). Also pending from MA-00: Export Studio tables.
3. Read-only reports: `php artisan invoices:source-report`, `php artisan inventory:transit-hold-report`; review listed records.
4. `php artisan finance:reconcile <org>` must report no variance.
5. `/system-health` must show no pending migration.

## Rollback
Revert the code, then `php artisan migrate:rollback --step=4` (CP-03..06) — only while no partial BL, partial /
consolidated invoice, invoice settlement or per-line return disposition exists. Otherwise keep the tables and columns:
the old code ignores them and full invoices keep working (`scope` defaults to `full`). Do not roll back the code after a
partial or consolidated invoice has been issued: the old code would read it as a full invoice of its primary order.
